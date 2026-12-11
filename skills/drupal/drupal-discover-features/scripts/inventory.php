<?php

declare(strict_types=1);

/**
 * Copyright (c) 2026 Pronovix and contributors
 *
 * For the full copyright and license information, please view
 * the LICENSE.md file that was distributed with this source code.
 *
 * @see https://github.com/Pronovix/skills/blob/main/LICENSE.md
 *
 */

/*
 * Prints a sorted inventory of the booted Drupal site as one JSON object. Drupal runs this
 * file: give it to Drush, from the project root.
 *
 *   {drush} php:script {skill-dir}/scripts/inventory.php > {inventory}
 *
 * It reads only: the extension lists, the entity, field, and plugin definitions, the
 * router, the permissions, the hook list, the event listeners, and the active and sync
 * configuration. It writes nothing. The same code and database give the same output.
 *
 * Output fields:
 *   drupal          version, profile, config_sync (the directory as settings.php gives it,
 *                   or null).
 *   extensions      custom: [{name, type, label, package, path, dependencies}].
 *                   contrib: [{project, version, path, extensions}].
 *                   core: enabled core extension names.
 *                   An extension is custom when its path has no "/contrib/" segment, is
 *                   outside core/, and info.yml has no project key (Drupal.org packaging).
 *   entity_types    [{id, label, group (content | configuration), provider, bundle_of,
 *                   bundle_entity_type, admin_permission}] for the entity types of
 *                   custom extensions, and the bundle config entity types of every
 *                   extension.
 *   bundles         [{entity_type, bundle, label, provider, config, fields [{name, type,
 *                   target_type, provider}], workflow}]: every bundle of a content
 *                   entity type that has a bundle entity type, a custom provider, or
 *                   fields to list. fields lists the configurable fields and the
 *                   base fields of custom extensions. config is the name of the bundle
 *                   config entity (node.type.page), or null.
 *   custom          [{name, routes [{name, path, access {requirement: value}}],
 *                   permissions, hooks, event_listeners [{event, listener}], plugins
 *                   {manager: [plugin id]}, services}]: one entry per enabled custom
 *                   extension. A route belongs to an extension when its controller,
 *                   form, or access class is in the extension namespace, its name starts
 *                   with "{extension}.", or it is an "entity.{type}." route of an entity
 *                   type that the extension provides.
 *   roles           [{id, label, is_admin, permissions}].
 *   workflows       [{id, label, type, states, transitions [{id, from, to}], bundles}].
 *   config_splits   [{id, label, status, modules, themes}].
 *   config_names    The names of the active configuration, sorted.
 *   config_drift    {only_active, only_sync, different}: the config names that differ
 *                   between the active configuration and the sync directory, after the
 *                   import transformers (config_split) run. null without a sync
 *                   directory.
 *
 * Exit codes: 0 success; the script throws on a broken site, and Drush exits non-zero.
 */

namespace DrupalDiscoverFeatures\Inventory;

use Drupal\Core\Config\Entity\ConfigEntityInterface;
use Drupal\Core\Config\Entity\ConfigEntityTypeInterface;
use Drupal\Core\Config\StorageComparer;
use Drupal\Core\Config\StorageInterface;
use Drupal\Core\Entity\ContentEntityTypeInterface;
use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Entity\EntityTypeBundleInfoInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Extension\Extension;
use Drupal\Core\Extension\ExtensionList;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\KeyValueStore\KeyValueFactoryInterface;
use Drupal\Core\Routing\RouteProviderInterface;
use Drupal\Core\Site\Settings;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/** Route requirements that are not access checks. */
const NON_ACCESS_REQUIREMENTS = ['_format', '_method', '_content_type_format', '_module_dependencies'];

/**
 * The code facts of one custom extension.
 */
final class CustomCode
{
    /** @var list<array{name: string, path: string, access: array<string, mixed>}> */
    public array $routes = [];

    /** @var list<string> */
    public array $permissions = [];

    /** @var list<string> */
    public array $hooks = [];

    /** @var list<array{event: string, listener: string}> */
    public array $eventListeners = [];

    /** @var array<string, list<string>> */
    public array $plugins = [];

    /** @var list<string> */
    public array $services = [];

    public function __construct(public readonly string $name) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        usort($this->routes, static fn(array $a, array $b): int => $a['name'] <=> $b['name']);
        usort($this->eventListeners, static fn(array $a, array $b): int => [$a['event'], $a['listener']] <=> [$b['event'], $b['listener']]);
        ksort($this->plugins);
        $plugins = array_map(static function (array $ids): array {
            sort($ids);

            return $ids;
        }, $this->plugins);

        return [
            'name' => $this->name,
            'routes' => $this->routes,
            'permissions' => sortedUnique($this->permissions),
            'hooks' => sortedUnique($this->hooks),
            'event_listeners' => $this->eventListeners,
            'plugins' => (object) $plugins,
            'services' => sortedUnique($this->services),
        ];
    }
}

/**
 * @param list<string> $values
 *
 * @return list<string>
 */
function sortedUnique(array $values): array
{
    $values = array_values(array_unique($values));
    sort($values);

    return $values;
}

/**
 * The parts of an extension list that this script reads.
 *
 * @return array{module: ExtensionList, theme: ExtensionList, profile: ExtensionList}
 */
function extensionLists(): array
{
    $lists = [];
    foreach (['module', 'theme', 'profile'] as $type) {
        $list = \Drupal::service('extension.list.' . $type);
        assert($list instanceof ExtensionList);
        $lists[$type] = $list;
    }

    return $lists;
}

/**
 * The enabled extensions, keyed by name.
 *
 * @return array<string, Extension>
 */
function enabledExtensions(): array
{
    $enabled = [];
    foreach (extensionLists() as $type => $list) {
        foreach ($list->getList() as $name => $extension) {
            $status = property_exists($extension, 'status') ? $extension->status : 0;
            if ('profile' === $type ? $name === \Drupal::installProfile() : 1 === $status) {
                $enabled[(string) $name] = $extension;
            }
        }
    }

    ksort($enabled);

    return $enabled;
}

function origin(Extension $extension): string
{
    $path = $extension->getPath();
    $info = is_array($extension->info ?? null) ? $extension->info : [];
    if (str_starts_with($path, 'core/')) {
        return 'core';
    }

    return isset($info['project']) || str_contains('/' . $path . '/', '/contrib/') ? 'contrib' : 'custom';
}

/**
 * @param array<string, Extension> $enabled
 *
 * @return array{custom: list<array<string, mixed>>, contrib: list<array<string, mixed>>, core: list<string>}
 */
function extensions(array $enabled): array
{
    $custom = [];
    $contrib = [];
    $core = [];
    foreach ($enabled as $name => $extension) {
        $info = is_array($extension->info ?? null) ? $extension->info : [];
        $origin = origin($extension);
        if ('core' === $origin) {
            $core[] = $name;
        } elseif ('custom' === $origin) {
            $dependencies = is_array($info['dependencies'] ?? null) ? array_values(array_filter($info['dependencies'], is_string(...))) : [];
            sort($dependencies);
            $custom[] = [
                'name' => $name,
                'type' => $extension->getType(),
                'label' => is_string($info['name'] ?? null) ? $info['name'] : $name,
                'package' => is_string($info['package'] ?? null) ? $info['package'] : null,
                'path' => $extension->getPath(),
                'dependencies' => $dependencies,
            ];
        } else {
            $project = is_string($info['project'] ?? null) ? $info['project'] : $name;
            $contrib[$project] ??= [
                'project' => $project,
                'version' => is_string($info['version'] ?? null) ? $info['version'] : null,
                'path' => $extension->getPath(),
                'extensions' => [],
            ];
            $contrib[$project]['extensions'][] = $name;
            if (strlen($extension->getPath()) < strlen($contrib[$project]['path'])) {
                $contrib[$project]['path'] = $extension->getPath();
            }
        }
    }

    ksort($contrib);

    return ['custom' => $custom, 'contrib' => array_values($contrib), 'core' => $core];
}

function entityTypeManager(): EntityTypeManagerInterface
{
    $service = \Drupal::service('entity_type.manager');
    assert($service instanceof EntityTypeManagerInterface);

    return $service;
}

/**
 * @param list<string> $customNames
 *
 * @return list<array<string, mixed>>
 */
function entityTypes(array $customNames): array
{
    $types = [];
    foreach (entityTypeManager()->getDefinitions() as $id => $type) {
        if (!in_array($type->getProvider(), $customNames, true) && null === $type->getBundleOf()) {
            continue;
        }

        $types[$id] = [
            'id' => $id,
            'label' => (string) $type->getLabel(),
            'group' => $type instanceof ContentEntityTypeInterface ? 'content' : 'configuration',
            'provider' => $type->getProvider(),
            'bundle_of' => $type->getBundleOf(),
            'bundle_entity_type' => $type->getBundleEntityType(),
            'admin_permission' => is_string($type->getAdminPermission()) ? $type->getAdminPermission() : null,
        ];
    }

    ksort($types);

    return array_values($types);
}

/**
 * @param list<string> $customNames
 * @param array<string, list<string>> $workflowBundles "entity_type.bundle" => workflow IDs
 *
 * @return list<array<string, mixed>>
 */
function bundles(array $customNames, array $workflowBundles): array
{
    $bundleInfo = \Drupal::service('entity_type.bundle.info');
    $fieldManager = \Drupal::service('entity_field.manager');
    assert($bundleInfo instanceof EntityTypeBundleInfoInterface && $fieldManager instanceof EntityFieldManagerInterface);
    $bundles = [];
    foreach (entityTypeManager()->getDefinitions() as $entityTypeId => $type) {
        if (!$type instanceof ContentEntityTypeInterface) {
            continue;
        }

        $bundleTypeId = $type->getBundleEntityType();
        $bundleType = null === $bundleTypeId ? null : entityTypeManager()->getDefinition($bundleTypeId, false);
        $provider = null === $bundleType ? $type->getProvider() : $bundleType->getProvider();
        $configPrefix = $bundleType instanceof ConfigEntityTypeInterface ? $bundleType->getConfigPrefix() : null;
        foreach ($bundleInfo->getBundleInfo($entityTypeId) as $bundle => $info) {
            $fields = [];
            foreach ($fieldManager->getFieldDefinitions($entityTypeId, (string) $bundle) as $name => $field) {
                $fieldProvider = $field->getFieldStorageDefinition()->getProvider();
                if (!$field->getFieldStorageDefinition()->isBaseField() || in_array($fieldProvider, $customNames, true)) {
                    $fields[] = field((string) $name, $field);
                }
            }

            if (null === $bundleTypeId && [] === $fields && !in_array($type->getProvider(), $customNames, true)) {
                continue;
            }

            usort($fields, static fn(array $a, array $b): int => $a['name'] <=> $b['name']);
            $key = $entityTypeId . '.' . $bundle;
            $bundles[$key] = [
                'entity_type' => $entityTypeId,
                'bundle' => (string) $bundle,
                'label' => bundleLabel($info, (string) $bundle),
                'provider' => $provider,
                'config' => null === $configPrefix ? null : $configPrefix . '.' . $bundle,
                'fields' => $fields,
                'workflow' => $workflowBundles[$key] ?? [],
            ];
        }
    }

    ksort($bundles);

    return array_values($bundles);
}

function bundleLabel(mixed $info, string $bundle): string
{
    $label = is_array($info) ? ($info['label'] ?? null) : null;

    return is_string($label) || $label instanceof \Stringable ? (string) $label : $bundle;
}

/**
 * @return array{name: string, type: string, target_type: ?string, provider: ?string}
 */
function field(string $name, FieldDefinitionInterface $field): array
{
    $target = $field->getSetting('target_type');

    return [
        'name' => $name,
        'type' => $field->getType(),
        'target_type' => is_string($target) ? $target : null,
        'provider' => $field->getFieldStorageDefinition()->getProvider(),
    ];
}

/**
 * The routes, permissions, hooks, event listeners, plugins, and services of each enabled
 * custom extension.
 *
 * @param list<string> $customNames
 *
 * @return list<array<string, mixed>>
 */
function customCode(array $customNames): array
{
    /** @var array<string, CustomCode> $code */
    $code = [];
    foreach ($customNames as $name) {
        $code[$name] = new CustomCode($name);
    }

    $routeProvider = \Drupal::service('router.route_provider');
    assert($routeProvider instanceof RouteProviderInterface);
    $namespaces = [];
    foreach ($customNames as $name) {
        $namespaces['Drupal\\' . $name . '\\'] = $name;
    }

    $entityRoutes = [];
    foreach (entityTypeManager()->getDefinitions() as $id => $type) {
        if (in_array($type->getProvider(), $customNames, true)) {
            $entityRoutes['entity.' . $id . '.'] = $type->getProvider();
        }
    }

    foreach ($routeProvider->getAllRoutes() as $routeName => $route) {
        $owner = routeOwner((string) $routeName, array_values($route->getDefaults()), array_values($route->getRequirements()), $namespaces) ?? entityRouteOwner((string) $routeName, $entityRoutes);
        if (null === $owner) {
            continue;
        }

        $access = [];
        foreach ($route->getRequirements() as $key => $value) {
            if (str_starts_with((string) $key, '_') && !in_array($key, NON_ACCESS_REQUIREMENTS, true)) {
                $access[(string) $key] = $value;
            }
        }

        ksort($access);
        $code[$owner]->routes[] = ['name' => (string) $routeName, 'path' => $route->getPath(), 'access' => $access];
    }

    // The user module is not on the autoloader outside a site, so the handler is not typed.
    $permissions = \Drupal::service('user.permissions');
    $definitions = method_exists($permissions, 'getPermissions') ? $permissions->getPermissions() : [];
    foreach (is_array($definitions) ? $definitions : [] as $permission => $definition) {
        $provider = is_array($definition) ? ($definition['provider'] ?? null) : null;
        if (is_string($provider) && isset($code[$provider])) {
            $code[$provider]->permissions[] = (string) $permission;
        }
    }

    $keyValue = \Drupal::service('keyvalue');
    assert($keyValue instanceof KeyValueFactoryInterface);
    $hookList = $keyValue->get('hook_data')->get('hook_list', []);
    foreach (is_array($hookList) ? $hookList : [] as $hook => $implementations) {
        foreach (is_array($implementations) ? $implementations : [] as $module) {
            if (is_string($module) && isset($code[$module])) {
                $code[$module]->hooks[] = (string) $hook;
            }
        }
    }

    $dispatcher = \Drupal::service('event_dispatcher');
    assert($dispatcher instanceof EventDispatcherInterface);
    foreach ($dispatcher->getListeners() as $event => $listeners) {
        foreach (is_array($listeners) ? $listeners : [] as $listener) {
            $class = is_array($listener) && is_object($listener[0] ?? null) ? $listener[0]::class : null;
            $owner = null === $class ? null : namespaceOwner($class, $namespaces);
            if (null !== $owner && is_string($listener[1] ?? null)) {
                $code[$owner]->eventListeners[] = ['event' => (string) $event, 'listener' => $class . '::' . $listener[1]];
            }
        }
    }

    $container = \Drupal::getContainer();
    $kernel = \Drupal::service('kernel');
    $definition = method_exists($kernel, 'getCachedContainerDefinition') ? $kernel->getCachedContainerDefinition() : null;
    $services = is_array($definition) && is_array($definition['services'] ?? null) ? $definition['services'] : [];
    foreach ($services as $id => $service) {
        $id = (string) $id;
        $data = is_string($service) ? @unserialize($service, ['allowed_classes' => false]) : $service;
        $class = is_array($data) && is_string($data['class'] ?? null) ? $data['class'] : null;
        $owner = namespaceOwner($class ?? $id, $namespaces) ?? idOwner($id, $customNames);
        if (null !== $owner) {
            $code[$owner]->services[] = $id;
        }

        if (!str_starts_with($id, 'plugin.manager.') || !$container->has($id)) {
            continue;
        }

        $manager = $container->get($id);
        if (!is_object($manager) || !method_exists($manager, 'getDefinitions')) {
            continue;
        }

        $definitions = $manager->getDefinitions();
        foreach (is_array($definitions) ? $definitions : [] as $pluginId => $plugin) {
            $provider = is_array($plugin) ? ($plugin['provider'] ?? null) : (is_object($plugin) && method_exists($plugin, 'getProvider') ? $plugin->getProvider() : null);
            if (is_string($provider) && isset($code[$provider])) {
                $code[$provider]->plugins[substr($id, strlen('plugin.manager.'))][] = (string) $pluginId;
            }
        }
    }

    return array_values(array_map(static fn(CustomCode $entry): array => $entry->toArray(), $code));
}

/**
 * The custom extension that owns a route: its controller, form, entity, or access class
 * is in the extension's namespace, else the route name starts with "{extension}.".
 *
 * @param list<mixed> $defaults
 * @param list<mixed> $requirements
 * @param array<string, string> $namespaces
 */
function routeOwner(string $name, array $defaults, array $requirements, array $namespaces): ?string
{
    foreach ([...$defaults, ...$requirements] as $value) {
        if (is_string($value) && null !== ($owner = namespaceOwner(ltrim($value, '\\'), $namespaces))) {
            return $owner;
        }
    }

    return idOwner($name, array_values($namespaces));
}

/**
 * @param array<string, string> $entityRoutes "entity.{type}." => extension
 */
function entityRouteOwner(string $name, array $entityRoutes): ?string
{
    foreach ($entityRoutes as $prefix => $owner) {
        if (str_starts_with($name, $prefix)) {
            return $owner;
        }
    }

    return null;
}

/**
 * @param array<string, string> $namespaces
 */
function namespaceOwner(string $class, array $namespaces): ?string
{
    foreach ($namespaces as $namespace => $name) {
        if (str_starts_with(ltrim($class, '\\'), $namespace)) {
            return $name;
        }
    }

    return null;
}

/**
 * @param list<string> $names
 */
function idOwner(string $id, array $names): ?string
{
    foreach ($names as $name) {
        if (str_starts_with($id, $name . '.')) {
            return $name;
        }
    }

    return null;
}

/**
 * @return list<array<string, mixed>>
 */
function roles(): array
{
    $roles = [];
    foreach (entityTypeManager()->getStorage('user_role')->loadMultiple() as $role) {
        $permissions = method_exists($role, 'getPermissions') ? $role->getPermissions() : [];
        $permissions = is_array($permissions) ? array_values(array_filter($permissions, is_string(...))) : [];
        sort($permissions);
        $roles[] = [
            'id' => (string) $role->id(),
            'label' => (string) $role->label(),
            'is_admin' => method_exists($role, 'isAdmin') && true === $role->isAdmin(),
            'permissions' => $permissions,
        ];
    }

    usort($roles, static fn(array $a, array $b): int => $a['id'] <=> $b['id']);

    return $roles;
}

/**
 * @return list<array<string, mixed>>
 */
function workflows(): array
{
    if (!entityTypeManager()->hasDefinition('workflow')) {
        return [];
    }

    $workflows = [];
    foreach (entityTypeManager()->getStorage('workflow')->loadMultiple() as $workflow) {
        $settings = $workflow instanceof ConfigEntityInterface ? $workflow->get('type_settings') : null;
        $settings = is_array($settings) ? $settings : [];
        $states = is_array($settings['states'] ?? null) ? array_map(strval(...), array_keys($settings['states'])) : [];
        sort($states);
        $transitions = [];
        foreach (is_array($settings['transitions'] ?? null) ? $settings['transitions'] : [] as $id => $transition) {
            $from = is_array($transition) && is_array($transition['from'] ?? null) ? array_values(array_filter($transition['from'], is_string(...))) : [];
            sort($from);
            $transitions[] = ['id' => (string) $id, 'from' => $from, 'to' => is_array($transition) && is_string($transition['to'] ?? null) ? $transition['to'] : null];
        }

        usort($transitions, static fn(array $a, array $b): int => $a['id'] <=> $b['id']);
        $bundles = [];
        foreach (is_array($settings['entity_types'] ?? null) ? $settings['entity_types'] : [] as $entityType => $list) {
            foreach (is_array($list) ? $list : [] as $bundle) {
                $bundles[] = $entityType . '.' . (is_scalar($bundle) ? (string) $bundle : '');
            }
        }

        sort($bundles);
        $type = $workflow instanceof ConfigEntityInterface ? $workflow->get('type') : null;
        $workflows[] = ['id' => (string) $workflow->id(), 'label' => (string) $workflow->label(), 'type' => is_string($type) ? $type : null, 'states' => $states, 'transitions' => $transitions, 'bundles' => $bundles];
    }

    usort($workflows, static fn(array $a, array $b): int => $a['id'] <=> $b['id']);

    return $workflows;
}

/**
 * @param list<array<string, mixed>> $workflows
 *
 * @return array<string, list<string>>
 */
function workflowBundles(array $workflows): array
{
    $map = [];
    foreach ($workflows as $workflow) {
        foreach (is_array($workflow['bundles']) ? $workflow['bundles'] : [] as $bundle) {
            if (is_string($bundle) && is_string($workflow['id'])) {
                $map[$bundle][] = $workflow['id'];
            }
        }
    }

    return $map;
}

/**
 * @return list<array<string, mixed>>
 */
function configSplits(): array
{
    $splits = [];
    $factory = \Drupal::configFactory();
    foreach ($factory->listAll('config_split.config_split.') as $name) {
        if (!is_string($name)) {
            continue;
        }

        $config = $factory->get($name);
        $modules = $config->get('module');
        $themes = $config->get('theme');
        $modules = is_array($modules) ? array_map(strval(...), array_keys($modules)) : [];
        $themes = is_array($themes) ? array_map(strval(...), array_keys($themes)) : [];
        sort($modules);
        sort($themes);
        $status = $config->get('status');
        $label = $config->get('label');
        $splits[] = [
            'id' => substr($name, strlen('config_split.config_split.')),
            'label' => is_string($label) ? $label : null,
            'status' => true === $status,
            'modules' => $modules,
            'themes' => $themes,
        ];
    }

    return $splits;
}

/**
 * @return array{only_active: list<string>, only_sync: list<string>, different: list<string>}|null
 */
function configDrift(): ?array
{
    $directory = Settings::get('config_sync_directory');
    $container = \Drupal::getContainer();
    if (!is_string($directory) || '' === $directory || !is_dir($directory) || !$container->has('config.storage.sync')) {
        return null;
    }

    $sync = $container->get('config.storage.sync');
    $active = $container->get('config.storage');
    assert($sync instanceof StorageInterface && $active instanceof StorageInterface);
    if ($container->has('config.import_transformer')) {
        $transformer = $container->get('config.import_transformer');
        if (is_object($transformer) && method_exists($transformer, 'transform')) {
            $transformed = $transformer->transform($sync);
            assert($transformed instanceof StorageInterface);
            $sync = $transformed;
        }
    }

    $comparer = new StorageComparer($sync, $active);
    $comparer->createChangelist();

    $drift = ['only_active' => [], 'only_sync' => [], 'different' => []];
    foreach ($comparer->getAllCollectionNames() as $collection) {
        if (!is_string($collection)) {
            continue;
        }

        $prefix = StorageInterface::DEFAULT_COLLECTION === $collection ? '' : $collection . ':';
        foreach (['delete' => 'only_active', 'create' => 'only_sync', 'update' => 'different'] as $op => $key) {
            foreach ($comparer->getChangelist($op, $collection) as $name) {
                $drift[$key][] = $prefix . (is_scalar($name) ? (string) $name : '');
            }
        }
    }

    foreach ($drift as &$names) {
        sort($names);
    }

    unset($names);

    return $drift;
}

function main(): void
{
    $enabled = enabledExtensions();
    $extensions = extensions($enabled);
    $customNames = array_values(array_filter(array_column($extensions['custom'], 'name'), is_string(...)));
    $workflows = workflows();
    $directory = Settings::get('config_sync_directory');

    $output = [
        'drupal' => [
            'version' => \Drupal::VERSION,
            'profile' => \Drupal::installProfile(),
            'config_sync' => is_string($directory) && '' !== $directory ? $directory : null,
        ],
        'extensions' => $extensions,
        'entity_types' => entityTypes($customNames),
        'bundles' => bundles($customNames, workflowBundles($workflows)),
        'custom' => customCode($customNames),
        'roles' => roles(),
        'workflows' => $workflows,
        'config_splits' => configSplits(),
        'config_names' => \Drupal::configFactory()->listAll(),
        'config_drift' => configDrift(),
    ];

    echo json_encode($output, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), "\n";
}

main();
