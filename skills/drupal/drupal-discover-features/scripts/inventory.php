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
 *   {drush} php:script {skill-dir}/scripts/inventory.php > {inventory} 2> {inventory-log}
 *
 * It reads only: the extension lists, the entity, field, and plugin definitions, the
 * router, the permissions, the hook list, the event listeners, and the active and sync
 * configuration. It writes nothing. The same code and database give the same output.
 *
 * Output fields:
 *   drupal          version, profile, config_sync (the directory as settings.php gives it,
 *                   or null).
 *   extensions      custom: [{name, type, label, package, path, dependencies}].
 *                   contrib: [{project, version, path, extensions, config_entities
 *                   [{entity_type, id, label, status, config}], configs [{name, status}],
 *                   access {hooks, access_checks, auth_providers}, config_ignore}].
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
 *                   {manager: [plugin id]}, services, config_entities [{entity_type,
 *                   id, label, status, config}], config_ignore}]: one entry per enabled
 *                   custom extension. A route belongs to an extension when its controller,
 *                   form, or access class is in the extension namespace, its callable is a
 *                   service owned by the extension, its name starts with "{extension}.", or
 *                   it is an "entity.{type}." route of an entity type that the extension
 *                   provides.
 *   roles           [{entity_type, id, label, provider, config, is_admin, permissions}]:
 *                   every permission-bearing config entity type.
 *   workflows       [{id, label, type, states, transitions [{id, from, to}], bundles}].
 *   core_config_entities
 *                   {entity_type_id: [id, ...]} for non-default core config entities.
 *   config_splits   [{id, label, status, modules, themes}].
 *   route_paths     Sorted unique paths of all active routes on the site.
 *   config_names    The names of the active configuration, sorted.
 *   config_drift    {only_active, only_sync, different}: the config names that differ
 *                   between the active configuration and the sync directory, after the
 *                   import transformers (config_split) run. null without a sync
 *                   directory.
 *   warnings        [{source, error, subdir}]: non-fatal discovery failures (for example a
 *                   plugin manager whose constructor or deriver threw), sorted by source.
 *                   subdir is the manager's $subdir (such as "Plugin/Block"), or null.
 *
 * Exit codes: 0 success (including when warnings is non-empty); the script throws on a
 * broken site, and Drush exits non-zero.
 */

namespace DrupalDiscoverFeatures\Inventory;

use Drupal\Component\Serialization\Yaml;
use Drupal\Core\Access\CheckProviderInterface;
use Drupal\Core\Authentication\AuthenticationCollectorInterface;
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
use ReflectionObject;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Routing\Route;
use Throwable;

/** Route requirements that are not access checks. */
const NON_ACCESS_REQUIREMENTS = ['_format', '_method', '_content_type_format', '_module_dependencies'];

/** Core config entity types already represented by fields, displays, or workflows. */
const EXCLUDED_CONFIG_ENTITY_TYPES = ['workflow', 'field_config', 'field_storage_config', 'entity_view_display', 'entity_form_display', 'base_field_override'];

/** Route default/requirement keys whose values can be service-ID callables. */
const ROUTE_CALLABLE_KEYS = ['_controller', '_form', '_custom_access', '_access_callback'];

/** Maximum length (in characters) of a formatted warning message. */
const WARNING_MESSAGE_MAX_LENGTH = 200;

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

    /** @var list<array{entity_type: string, id: string, label: string, status: bool, config: string}> */
    public array $configEntities = [];

    public function __construct(public readonly string $name) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        usort($this->routes, static fn(array $a, array $b): int => $a['name'] <=> $b['name']);
        usort($this->eventListeners, static fn(array $a, array $b): int => [$a['event'], $a['listener']] <=> [$b['event'], $b['listener']]);
        usort($this->configEntities, static fn(array $a, array $b): int => $a['config'] <=> $b['config']);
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
            'config_entities' => $this->configEntities,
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
 * @param array<string, Route> $routes
 * @param list<array{source: string, error: string, subdir: ?string}> $warnings
 *
 * @return list<array<string, mixed>>
 */
function customCode(array $customNames, array $routes, array &$warnings): array
{
    /** @var array<string, CustomCode> $code */
    $code = [];
    foreach ($customNames as $name) {
        $code[$name] = new CustomCode($name);
    }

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

    $container = \Drupal::getContainer();
    $kernel = \Drupal::service('kernel');
    $definition = method_exists($kernel, 'getCachedContainerDefinition') ? $kernel->getCachedContainerDefinition() : null;
    $services = is_array($definition) && is_array($definition['services'] ?? null) ? $definition['services'] : [];
    $serviceOwners = [];
    foreach ($services as $id => $service) {
        $id = (string) $id;
        $serviceDef = is_string($service) ? @unserialize($service, ['allowed_classes' => false]) : $service;
        $class = is_array($serviceDef) && is_string($serviceDef['class'] ?? null) ? $serviceDef['class'] : null;
        $owner = namespaceOwner($class ?? $id, $namespaces) ?? idOwner($id, $customNames);
        if (null !== $owner) {
            $code[$owner]->services[] = $id;
            $serviceOwners[$id] = $owner;
        }

        if (!str_starts_with($id, 'plugin.manager.') || !$container->has($id)) {
            continue;
        }

        $manager = null;
        try {
            $manager = $container->get($id);
            if (!is_object($manager) || !method_exists($manager, 'getDefinitions')) {
                continue;
            }

            $definitions = $manager->getDefinitions();
        } catch (Throwable $error) {
            $warnings[] = [
                'source' => $id,
                'error' => formatWarningError($error),
                'subdir' => is_object($manager) ? pluginManagerSubdir($manager) : null,
            ];
            continue;
        }

        foreach (is_array($definitions) ? $definitions : [] as $pluginId => $plugin) {
            $provider = is_array($plugin) ? ($plugin['provider'] ?? null) : (is_object($plugin) && method_exists($plugin, 'getProvider') ? $plugin->getProvider() : null);
            if (is_string($provider) && isset($code[$provider])) {
                $code[$provider]->plugins[substr($id, strlen('plugin.manager.'))][] = (string) $pluginId;
            }
        }
    }

    foreach ($routes as $routeName => $route) {
        $owner = routeOwner($routeName, $route->getDefaults(), $route->getRequirements(), $namespaces, $serviceOwners) ?? entityRouteOwner($routeName, $entityRoutes);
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

    return array_values(array_map(static fn(CustomCode $entry): array => $entry->toArray(), $code));
}

/**
 * Formats a caught exception as a deterministic, single-line warning message.
 */
function formatWarningError(Throwable $error): string
{
    $lines = preg_split('/\R/', $error->getMessage(), 2);
    $firstLine = is_array($lines) && isset($lines[0]) ? $lines[0] : $error->getMessage();
    $withoutPaths = preg_replace('/\s+(?:called\s+)?in\s+\S+\s+on\s+line\s+\d+\b/', '', $firstLine);
    $collapsed = preg_replace('/\s+/', ' ', is_string($withoutPaths) ? $withoutPaths : $firstLine);
    $message = trim(is_string($collapsed) ? $collapsed : $firstLine);
    if (mb_strlen($message, 'UTF-8') > WARNING_MESSAGE_MAX_LENGTH) {
        $message = mb_substr($message, 0, WARNING_MESSAGE_MAX_LENGTH - 3, 'UTF-8') . '...';
    }

    return '' === $message ? $error::class : $error::class . ': ' . $message;
}

/**
 * Reads a plugin manager's $subdir property (such as "Plugin/Block"), or null when unavailable.
 */
function pluginManagerSubdir(object $manager): ?string
{
    $reflection = new ReflectionObject($manager);
    while (false !== $reflection) {
        if ($reflection->hasProperty('subdir')) {
            $property = $reflection->getProperty('subdir');
            try {
                if (!$property->isInitialized($manager)) {
                    return null;
                }

                $value = $property->getValue($manager);
            } catch (Throwable) {
                return null;
            }
            if (!is_string($value)) {
                return null;
            }

            $normalized = trim(str_replace('\\', '/', $value), '/');

            return '' === $normalized ? null : $normalized;
        }

        $reflection = $reflection->getParentClass();
    }

    return null;
}

/**
 * The custom extension that owns a route: its controller, form, entity, or access class
 * is in the extension's namespace, its callable is a service owned by the extension,
 * else the route name starts with "{extension}.".
 *
 * @param array<string|int, mixed> $defaults
 * @param array<string|int, mixed> $requirements
 * @param array<string, string> $namespaces
 * @param array<string, string> $serviceOwners
 */
function routeOwner(string $name, array $defaults, array $requirements, array $namespaces, array $serviceOwners): ?string
{
    foreach ([$defaults, $requirements] as $bag) {
        foreach ($bag as $key => $value) {
            if (!is_string($value)) {
                continue;
            }

            if (null !== ($owner = namespaceOwner(ltrim($value, '\\'), $namespaces))) {
                return $owner;
            }

            if (in_array($key, ROUTE_CALLABLE_KEYS, true)) {
                $serviceId = str_contains($value, ':') ? explode(':', $value, 2)[0] : $value;
                if (isset($serviceOwners[$serviceId])) {
                    return $serviceOwners[$serviceId];
                }
            }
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
 * @return array{roles: list<array<string, mixed>>, entity_types: list<string>}
 */
function roles(): array
{
    $roles = [];
    $roleEntityTypes = [];
    $factory = \Drupal::configFactory();
    foreach (entityTypeManager()->getDefinitions() as $entityTypeId => $type) {
        if (!$type instanceof ConfigEntityTypeInterface) {
            continue;
        }

        $prefix = $type->getConfigPrefix();
        $propertiesToExport = $type->getPropertiesToExport();
        $exportsPermissions = is_array($propertiesToExport)
            && (in_array('permissions', $propertiesToExport, true) || array_key_exists('permissions', $propertiesToExport));
        $idKey = $type->getKey('id');
        $labelKey = $type->getKey('label');

        foreach ($factory->listAll($prefix . '.') as $configName) {
            if (!is_string($configName)) {
                continue;
            }

            $data = $factory->get($configName)->getRawData();
            if (!array_key_exists('permissions', $data) || !is_array($data['permissions']) || !array_is_list($data['permissions'])) {
                continue;
            }

            $permissions = [];
            $allStrings = true;
            foreach ($data['permissions'] as $permission) {
                if (!is_string($permission)) {
                    $allStrings = false;
                    break;
                }

                $permissions[] = $permission;
            }

            if (!$allStrings || (!$exportsPermissions && [] === $permissions)) {
                continue;
            }

            sort($permissions);
            $id = is_string($idKey) && '' !== $idKey && is_scalar($data[$idKey] ?? null)
                ? (string) $data[$idKey]
                : substr($configName, strlen($prefix . '.'));
            $label = is_string($labelKey) && '' !== $labelKey && is_scalar($data[$labelKey] ?? null)
                ? (string) $data[$labelKey]
                : $id;
            $roleEntityTypes[$entityTypeId] = true;
            $roles[] = [
                'entity_type' => $entityTypeId,
                'id' => $id,
                'label' => $label,
                'provider' => $type->getProvider(),
                'config' => $configName,
                'is_admin' => true === ($data['is_admin'] ?? false),
                'permissions' => $permissions,
            ];
        }
    }

    usort($roles, static fn(array $a, array $b): int => [$a['entity_type'], $a['id']] <=> [$b['entity_type'], $b['id']]);

    return ['roles' => $roles, 'entity_types' => array_keys($roleEntityTypes)];
}

/**
 * Strips uuid and _core and sorts associative keys recursively for install comparison.
 *
 * @param array<mixed> $data
 *
 * @return array<mixed>
 */
function normalizeConfigData(array $data): array
{
    unset($data['uuid'], $data['_core']);

    return sortAssociativeKeys($data);
}

/**
 * @param array<mixed> $data
 *
 * @return array<mixed>
 */
function sortAssociativeKeys(array $data): array
{
    foreach ($data as $key => $value) {
        if (is_array($value)) {
            $data[$key] = sortAssociativeKeys($value);
        }
    }

    if (!array_is_list($data)) {
        ksort($data);
    }

    return $data;
}

/**
 * Indexes config/install and config/optional YAML files for enabled core extensions.
 *
 * @param array<string, Extension> $enabled
 *
 * @return array<string, list<string>> config_name => [file_path, ...]
 */
function coreDefaultConfigFiles(array $enabled): array
{
    $files = [];
    foreach ($enabled as $extension) {
        if ('core' !== origin($extension)) {
            continue;
        }

        foreach (['config/install', 'config/optional'] as $subDir) {
            $dir = $extension->getPath() . '/' . $subDir;
            if (!is_dir($dir)) {
                continue;
            }

            $matched = glob($dir . '/*.yml');
            foreach (is_array($matched) ? $matched : [] as $file) {
                $name = basename($file, '.yml');
                $files[$name][] = $file;
            }
        }
    }

    return $files;
}

/**
 * Checks whether active config data matches any of the given default YAML files.
 *
 * @param array<mixed> $activeData
 * @param list<string> $files
 */
function matchesDefaultConfig(array $activeData, array $files): bool
{
    $normalizedActive = normalizeConfigData($activeData);
    foreach ($files as $file) {
        $raw = file_get_contents($file);
        if (false === $raw) {
            continue;
        }

        try {
            $decoded = Yaml::decode($raw);
        } catch (Throwable) {
            continue;
        }

        if (is_array($decoded) && $normalizedActive === normalizeConfigData($decoded)) {
            return true;
        }
    }

    return false;
}

/**
 * Collects non-bundle, non-role, non-workflow config entities for contrib, custom, and core.
 *
 * @param array<string, Extension> $enabled
 * @param array<string, string> $contribByExt extension => project
 * @param list<string> $roleEntityTypes
 *
 * @return array{
 *   contrib: array<string, list<array{entity_type: string, id: string, label: string, status: bool, config: string}>>,
 *   custom: array<string, list<array{entity_type: string, id: string, label: string, status: bool, config: string}>>,
 *   core: array<string, list<string>>,
 *   covered: array<string, true>
 * }
 */
function configEntities(array $enabled, array $contribByExt, array $roleEntityTypes): array
{
    $excludedTypes = array_flip([...EXCLUDED_CONFIG_ENTITY_TYPES, ...$roleEntityTypes]);
    $factory = \Drupal::configFactory();
    $coreDefaults = null;
    $contrib = [];
    $custom = [];
    $core = [];
    $covered = [];

    foreach (entityTypeManager()->getDefinitions() as $entityTypeId => $type) {
        $entityTypeId = (string) $entityTypeId;
        if (!$type instanceof ConfigEntityTypeInterface || null !== $type->getBundleOf() || isset($excludedTypes[$entityTypeId])) {
            continue;
        }

        $prefix = $type->getConfigPrefix();
        $idKey = $type->getKey('id');
        $labelKey = $type->getKey('label');
        $statusKey = $type->getKey('status');
        $statusField = is_string($statusKey) && '' !== $statusKey ? $statusKey : 'status';
        $provider = $type->getProvider();
        $providerOrigin = isset($enabled[$provider]) ? origin($enabled[$provider]) : 'core';

        foreach ($factory->listAll($prefix . '.') as $configName) {
            if (!is_string($configName)) {
                continue;
            }

            $data = $factory->get($configName)->getRawData();
            $id = is_string($idKey) && '' !== $idKey && is_scalar($data[$idKey] ?? null)
                ? (string) $data[$idKey]
                : substr($configName, strlen($prefix . '.'));
            $label = is_string($labelKey) && '' !== $labelKey && is_scalar($data[$labelKey] ?? null)
                ? (string) $data[$labelKey]
                : $id;
            $status = is_bool($data[$statusField] ?? null) ? $data[$statusField] : true;

            if ('contrib' === $providerOrigin && isset($contribByExt[$provider])) {
                $covered[$configName] = true;
                $contrib[$contribByExt[$provider]][] = [
                    'entity_type' => $entityTypeId,
                    'id' => $id,
                    'label' => $label,
                    'status' => $status,
                    'config' => $configName,
                ];
            } elseif ('custom' === $providerOrigin) {
                $covered[$configName] = true;
                $custom[$provider][] = [
                    'entity_type' => $entityTypeId,
                    'id' => $id,
                    'label' => $label,
                    'status' => $status,
                    'config' => $configName,
                ];
            } else {
                $coreDefaults ??= coreDefaultConfigFiles($enabled);
                if (!matchesDefaultConfig($data, $coreDefaults[$configName] ?? [])) {
                    $core[$entityTypeId][] = $id;
                }
            }
        }
    }

    foreach ($contrib as &$list) {
        usort($list, static fn(array $a, array $b): int => $a['config'] <=> $b['config']);
    }

    unset($list);
    foreach ($custom as &$list) {
        usort($list, static fn(array $a, array $b): int => $a['config'] <=> $b['config']);
    }

    unset($list);
    foreach ($core as &$ids) {
        sort($ids);
    }

    unset($ids);
    ksort($core);

    return ['contrib' => $contrib, 'custom' => $custom, 'core' => $core, 'covered' => $covered];
}

/**
 * Compares simple active configs of a contrib project's extensions against config/install.
 *
 * @param list<string> $projectExtensions
 * @param array<string, Extension> $enabled
 * @param list<string> $configNames
 * @param array<string, true> $coveredConfigs
 *
 * @return list<array{name: string, status: string}>
 */
function contribSimpleConfigs(array $projectExtensions, array $enabled, array $configNames, array $coveredConfigs): array
{
    $factory = \Drupal::configFactory();
    $configs = [];
    foreach ($configNames as $configName) {
        if (isset($coveredConfigs[$configName])) {
            continue;
        }

        $matchedExt = null;
        foreach ($projectExtensions as $extName) {
            if (str_starts_with($configName, $extName . '.')) {
                $matchedExt = $extName;
                break;
            }
        }

        if (null === $matchedExt) {
            continue;
        }

        $installFiles = [];
        foreach ([$matchedExt, ...$projectExtensions] as $extName) {
            $ext = $enabled[$extName] ?? null;
            if (null === $ext) {
                continue;
            }

            foreach (['config/install', 'config/optional'] as $subDir) {
                $candidate = $ext->getPath() . '/' . $subDir . '/' . $configName . '.yml';
                if (is_file($candidate)) {
                    $installFiles[$candidate] = $candidate;
                }
            }
        }

        if ([] === $installFiles) {
            $status = 'custom';
        } else {
            $activeData = $factory->get($configName)->getRawData();
            $status = matchesDefaultConfig($activeData, array_values($installFiles)) ? 'default' : 'modified';
        }

        $configs[] = ['name' => $configName, 'status' => $status];
    }

    usort($configs, static fn(array $a, array $b): int => $a['name'] <=> $b['name']);

    return $configs;
}

function isAccessHook(string $hook): bool
{
    return str_ends_with($hook, '_access') || in_array($hook, ['node_grants', 'node_access_records'], true);
}

/**
 * Collects access hooks, access checks, and auth providers per contrib project.
 *
 * @param array<string, string> $contribByExt extension => project
 *
 * @return array<string, array{hooks: list<string>, access_checks: list<string>, auth_providers: list<string>}>
 */
function contribAccess(array $contribByExt): array
{
    $hooks = [];
    $accessChecks = [];
    $authProviders = [];
    foreach (array_unique(array_values($contribByExt)) as $project) {
        $hooks[$project] = [];
        $accessChecks[$project] = [];
        $authProviders[$project] = [];
    }

    if ([] === $contribByExt) {
        return [];
    }

    $contribNamespaces = [];
    foreach (array_keys($contribByExt) as $extName) {
        $contribNamespaces['Drupal\\' . $extName . '\\'] = $extName;
    }

    $contribNames = array_keys($contribByExt);

    // 1. Access hooks: Drupal 11.1+ compiles OOP and procedural hooks into hook_list.
    $keyValue = \Drupal::service('keyvalue');
    assert($keyValue instanceof KeyValueFactoryInterface);
    $hookList = $keyValue->get('hook_data')->get('hook_list', []);
    if (is_array($hookList) && [] !== $hookList) {
        foreach ($hookList as $hook => $implementations) {
            $hook = (string) $hook;
            if (!isAccessHook($hook)) {
                continue;
            }

            foreach (is_array($implementations) ? $implementations : [] as $module) {
                if (is_string($module) && isset($contribByExt[$module])) {
                    $hooks[$contribByExt[$module]][] = $hook;
                }
            }
        }
    } else {
        $candidateHooks = ['entity_access', 'entity_create_access', 'entity_field_access', 'node_grants', 'node_access_records'];
        foreach (array_keys(entityTypeManager()->getDefinitions()) as $entityTypeId) {
            $candidateHooks[] = $entityTypeId . '_access';
            $candidateHooks[] = $entityTypeId . '_create_access';
        }

        $moduleHandler = \Drupal::moduleHandler();
        foreach (array_unique($candidateHooks) as $hook) {
            $moduleHandler->invokeAllWith($hook, static function (callable $callable, string $module) use ($hook, $contribByExt, &$hooks): void {
                if (isset($contribByExt[$module])) {
                    $hooks[$contribByExt[$module]][] = $hook;
                }
            });
        }
    }

    // 2. Auth providers from authentication_collector.
    $container = \Drupal::getContainer();
    if ($container->has('authentication_collector')) {
        $collector = $container->get('authentication_collector');
        if ($collector instanceof AuthenticationCollectorInterface) {
            foreach ($collector->getSortedProviders() as $providerId => $provider) {
                $owner = namespaceOwner($provider::class, $contribNamespaces);
                if (null !== $owner && isset($contribByExt[$owner])) {
                    $authProviders[$contribByExt[$owner]][] = (string) $providerId;
                }
            }
        }
    }

    // 3. Access checks from access_manager's CheckProvider (which is private in the container).
    if ($container->has('access_manager')) {
        $accessManager = $container->get('access_manager');
        if (is_object($accessManager)) {
            $managerRef = new ReflectionObject($accessManager);
            if ($managerRef->hasProperty('checkProvider')) {
                $checkProvider = $managerRef->getProperty('checkProvider')->getValue($accessManager);
                if ($checkProvider instanceof CheckProviderInterface) {
                    $providerRef = new ReflectionObject($checkProvider);
                    $checkIds = $providerRef->hasProperty('checkIds') ? $providerRef->getProperty('checkIds')->getValue($checkProvider) : [];
                    foreach (is_array($checkIds) ? $checkIds : [] as $serviceId) {
                        if (!is_string($serviceId)) {
                            continue;
                        }

                        $class = null;
                        try {
                            $callable = $checkProvider->loadCheck($serviceId);
                            if (is_array($callable) && is_object($callable[0] ?? null)) {
                                $class = $callable[0]::class;
                            }
                        } catch (Throwable) {
                            $class = null;
                        }

                        $owner = namespaceOwner($class ?? $serviceId, $contribNamespaces) ?? idOwner($serviceId, $contribNames);
                        if (null !== $owner && isset($contribByExt[$owner])) {
                            $accessChecks[$contribByExt[$owner]][] = $serviceId;
                        }
                    }
                }
            }
        }
    }

    $access = [];
    foreach (array_keys($hooks) as $project) {
        $access[$project] = [
            'hooks' => sortedUnique($hooks[$project]),
            'access_checks' => sortedUnique($accessChecks[$project]),
            'auth_providers' => sortedUnique($authProviders[$project]),
        ];
    }

    return $access;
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

/**
 * Extracts active config_ignore import patterns from config_ignore.settings.
 *
 * @param array<string, Extension> $enabled
 * @param list<string> $configNames
 *
 * @return list<string>
 */
function configIgnorePatterns(array $enabled, array $configNames): array
{
    if (!isset($enabled['config_ignore']) || !in_array('config_ignore.settings', $configNames, true)) {
        return [];
    }

    $raw = \Drupal::configFactory()->get('config_ignore.settings')->get('ignored_config_entities');
    if (!is_array($raw)) {
        return [];
    }

    if (array_key_exists('import', $raw) || array_key_exists('export', $raw)) {
        $raw = is_array($raw['import'] ?? null) ? $raw['import'] : [];
    }

    $all = flattenIgnorePatterns($raw);
    $negated = [];
    $positive = [];
    foreach ($all as $pattern) {
        if (str_starts_with($pattern, '~')) {
            $negated[substr($pattern, 1)] = true;
        } else {
            $positive[] = $pattern;
        }
    }

    return sortedUnique(array_values(array_filter($positive, static fn(string $pattern): bool => !isset($negated[$pattern]))));
}

/**
 * @param array<mixed> $entries
 *
 * @return list<string>
 */
function flattenIgnorePatterns(array $entries): array
{
    $patterns = [];
    foreach ($entries as $entry) {
        if (is_string($entry)) {
            $trimmed = trim($entry);
            if ('' !== $trimmed) {
                $patterns[] = $trimmed;
            }
        } elseif (is_array($entry)) {
            array_push($patterns, ...flattenIgnorePatterns($entry));
        }
    }

    return $patterns;
}

/**
 * Returns config_ignore patterns matching any of the given extensions or their configs.
 *
 * @param list<string> $patterns
 * @param list<string> $extensionNames
 * @param list<string> $ownedConfigs
 *
 * @return list<string>
 */
function matchingConfigIgnore(array $patterns, array $extensionNames, array $ownedConfigs): array
{
    if ([] === $patterns) {
        return [];
    }

    $matched = [];
    foreach ($patterns as $pattern) {
        $colon = strpos($pattern, ':');
        $configPattern = false === $colon ? $pattern : substr($pattern, 0, $colon);
        if ('' === $configPattern || str_starts_with($configPattern, '*')) {
            continue;
        }

        $hit = false;
        foreach ($extensionNames as $extName) {
            if (str_starts_with($configPattern, $extName . '.') || fnmatch($configPattern, $extName . '.', FNM_NOESCAPE)) {
                $hit = true;
                break;
            }
        }

        if (!$hit) {
            foreach ($ownedConfigs as $configName) {
                if (fnmatch($configPattern, $configName, FNM_NOESCAPE)) {
                    $hit = true;
                    break;
                }
            }
        }

        if ($hit) {
            $matched[] = $pattern;
        }
    }

    return sortedUnique($matched);
}

/**
 * Sorted unique paths of all active routes on the site.
 *
 * @param array<string, Route> $routes
 *
 * @return list<string>
 */
function routePaths(array $routes): array
{
    $paths = [];
    foreach ($routes as $route) {
        $paths[] = $route->getPath();
    }

    return sortedUnique($paths);
}

function main(): void
{
    $enabled = enabledExtensions();
    $extensions = extensions($enabled);
    $customNames = array_values(array_filter(array_column($extensions['custom'], 'name'), is_string(...)));
    $workflows = workflows();
    $bundles = bundles($customNames, workflowBundles($workflows));
    $roleData = roles();
    $roles = $roleData['roles'];
    $configNames = array_values(array_filter(\Drupal::configFactory()->listAll(), is_string(...)));

    $contribByExt = [];
    foreach ($extensions['contrib'] as $contribProject) {
        $projectName = is_string($contribProject['project'] ?? null) ? $contribProject['project'] : '';
        foreach (is_array($contribProject['extensions'] ?? null) ? $contribProject['extensions'] : [] as $extName) {
            if (is_string($extName) && '' !== $projectName) {
                $contribByExt[$extName] = $projectName;
            }
        }
    }

    $discoveredEntities = configEntities($enabled, $contribByExt, $roleData['entity_types']);
    $coveredConfigs = $discoveredEntities['covered'];
    foreach ($bundles as $bundle) {
        if (is_string($bundle['config'] ?? null)) {
            $coveredConfigs[$bundle['config']] = true;
        }
    }

    foreach ($roles as $role) {
        if (is_string($role['config'] ?? null)) {
            $coveredConfigs[$role['config']] = true;
        }
    }

    foreach ($workflows as $workflow) {
        if (is_string($workflow['id'] ?? null)) {
            $coveredConfigs['workflows.workflow.' . $workflow['id']] = true;
        }
    }

    $ignorePatterns = configIgnorePatterns($enabled, $configNames);
    $contribAccessMap = contribAccess($contribByExt);
    foreach ($extensions['contrib'] as &$project) {
        $projectName = is_string($project['project'] ?? null) ? $project['project'] : '';
        $projectExtensions = array_values(array_filter(is_array($project['extensions'] ?? null) ? $project['extensions'] : [], is_string(...)));
        $projectEntities = $discoveredEntities['contrib'][$projectName] ?? [];
        $projectConfigs = contribSimpleConfigs($projectExtensions, $enabled, $configNames, $coveredConfigs);
        $project['config_entities'] = $projectEntities;
        $project['configs'] = $projectConfigs;
        $project['access'] = $contribAccessMap[$projectName] ?? ['hooks' => [], 'access_checks' => [], 'auth_providers' => []];
        $project['config_ignore'] = matchingConfigIgnore($ignorePatterns, $projectExtensions, [...array_column($projectEntities, 'config'), ...array_column($projectConfigs, 'name')]);
    }

    unset($project);

    $routeProvider = \Drupal::service('router.route_provider');
    assert($routeProvider instanceof RouteProviderInterface);
    /** @var array<string, Route> $routes */
    $routes = [];
    foreach ($routeProvider->getAllRoutes() as $routeName => $route) {
        $routes[(string) $routeName] = $route;
    }

    /** @var list<array{source: string, error: string, subdir: ?string}> $warnings */
    $warnings = [];
    $custom = customCode($customNames, $routes, $warnings);
    usort($warnings, static fn(array $a, array $b): int => [$a['source'], $a['error']] <=> [$b['source'], $b['error']]);
    foreach ($custom as &$entry) {
        $name = is_string($entry['name'] ?? null) ? $entry['name'] : '';
        $customEntities = $discoveredEntities['custom'][$name] ?? [];
        $customConfigs = '' === $name ? [] : array_values(array_filter($configNames, static fn(string $configName): bool => str_starts_with($configName, $name . '.')));
        $entry['config_entities'] = $customEntities;
        $entry['config_ignore'] = matchingConfigIgnore($ignorePatterns, '' !== $name ? [$name] : [], [...array_column($customEntities, 'config'), ...$customConfigs]);
    }

    unset($entry);

    $directory = Settings::get('config_sync_directory');

    $output = [
        'drupal' => [
            'version' => \Drupal::VERSION,
            'profile' => \Drupal::installProfile(),
            'config_sync' => is_string($directory) && '' !== $directory ? $directory : null,
        ],
        'extensions' => $extensions,
        'entity_types' => entityTypes($customNames),
        'bundles' => $bundles,
        'custom' => $custom,
        'roles' => $roles,
        'workflows' => $workflows,
        'core_config_entities' => (object) $discoveredEntities['core'],
        'config_splits' => configSplits(),
        'route_paths' => routePaths($routes),
        'config_names' => $configNames,
        'config_drift' => configDrift(),
        'warnings' => $warnings,
    ];

    echo json_encode($output, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), "\n";
}

main();
