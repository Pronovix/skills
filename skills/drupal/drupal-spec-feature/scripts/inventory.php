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
 * Prints a sorted spec-depth inventory of the booted Drupal 11.4+ site as one JSON
 * object. Drupal runs this file via Drush, from the project root, either by file path
 * or over stdin:
 *
 *   {drush} php:script {skill-dir}/scripts/inventory.php > {inventory} 2> {inventory-log}
 *   {drush} php:script - < {skill-dir}/scripts/inventory.php > {inventory} 2> {inventory-log}
 *
 * It is strictly read-only: it writes nothing to the database, configuration, or disk.
 *
 * Exit codes: 0 success (non-fatal plugin manager failures are recorded in top-level
 * warnings [{source, error, subdir}], where subdir is the manager's $subdir or null);
 * throws on a broken site, and Drush exits non-zero.
 */

namespace DrupalSpecFeature\Inventory;

use Drupal\Component\Serialization\Yaml;
use Drupal\Core\Access\CheckProviderInterface;
use Drupal\Core\Asset\LibraryDiscoveryInterface;
use Drupal\Core\Authentication\AuthenticationCollectorInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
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
use Drupal\Core\TypedData\TypedDataManagerInterface;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionObject;
use RuntimeException;
use SplFileInfo;
use stdClass;
use Stringable;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Routing\Route;
use Throwable;

/** Route requirements that are not access checks. */
const NON_ACCESS_REQUIREMENTS = ['_format', '_method', '_content_type_format', '_module_dependencies'];

/** Core config entity types already represented by fields, displays, workflows, or views. */
const EXCLUDED_CONFIG_ENTITY_TYPES = ['workflow', 'field_config', 'field_storage_config', 'entity_view_display', 'entity_form_display', 'base_field_override', 'view', 'block'];

/** Route default/requirement keys whose values can be service-ID callables. */
const ROUTE_CALLABLE_KEYS = ['_controller', '_form', '_custom_access', '_access_callback'];

/** Route default keys extracted for presentation/spec inventory. */
const ROUTE_DEFAULT_KEYS = ['_controller', '_form', '_entity_form', '_entity_list', '_title', '_title_callback'];

/** Entity types audited for disguised-entity storage side effects. */
const DISGUISED_ENTITY_TYPES = ['node', 'taxonomy_term', 'paragraph', 'media'];

/** Service definition keys that can hold nested service references. */
const SERVICE_DEF_ARG_KEYS = ['arguments', 'calls', 'properties', 'factory', 'configurator'];

/** Standard Drupal PHP test suites under tests/src/. */
const TEST_SUITES = ['Unit', 'Kernel', 'Functional', 'FunctionalJavascript', 'ExistingSite', 'ExistingSiteJavascript'];

/** Maximum length (in characters) of a formatted warning message. */
const WARNING_MESSAGE_MAX_LENGTH = 200;

/**
 * The code and asset facts of one custom extension.
 */
final class CustomCode
{
    /** @var list<array{name: string, path: string, methods: list<string>, defaults: array<string, string>, access: array<string, mixed>}> */
    public array $routes = [];

    /** @var list<string> */
    public array $permissions = [];

    /** @var list<string> */
    public array $hooks = [];

    /** @var list<array{event: string, listener: string}> */
    public array $eventListeners = [];

    /** @var array<string, list<array{id: string, class: ?string}>> */
    public array $plugins = [];

    /** @var list<string> */
    public array $services = [];

    /** @var list<array{id: string, label: string, theme: string, region: string, plugin: string, status: bool, config: string, visibility: list<string>}> */
    public array $blocks = [];

    /** @var list<array{name: string, css: list<string>, js: list<string>, dependencies: list<string>}> */
    public array $libraries = [];

    /** @var list<string> */
    public array $templates = [];

    /** @var list<string> */
    public array $themeFiles = [];

    /** @var array<string, list<string>> */
    public array $tests = [
        'Unit' => [],
        'Kernel' => [],
        'Functional' => [],
        'FunctionalJavascript' => [],
        'ExistingSite' => [],
        'ExistingSiteJavascript' => [],
    ];

    /** @var list<array{entity_type: string, id: string, label: string, status: bool, config: string}> */
    public array $configEntities = [];

    /** @var list<string> */
    public array $configIgnore = [];

    public function __construct(
        public readonly string $name,
        public readonly bool $packageJson,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        usort($this->routes, static fn(array $a, array $b): int => $a['name'] <=> $b['name']);
        usort($this->eventListeners, static fn(array $a, array $b): int => [$a['event'], $a['listener']] <=> [$b['event'], $b['listener']]);
        usort($this->blocks, static fn(array $a, array $b): int => $a['config'] <=> $b['config']);
        usort($this->libraries, static fn(array $a, array $b): int => $a['name'] <=> $b['name']);
        usort($this->configEntities, static fn(array $a, array $b): int => $a['config'] <=> $b['config']);
        ksort($this->plugins);
        $plugins = array_map(static function (array $items): array {
            usort($items, static fn(array $a, array $b): int => $a['id'] <=> $b['id']);

            return $items;
        }, $this->plugins);

        $tests = [];
        foreach (TEST_SUITES as $suite) {
            $list = $this->tests[$suite] ?? [];
            sort($list);
            $tests[$suite] = $list;
        }

        return [
            'name' => $this->name,
            'package_json' => $this->packageJson,
            'routes' => $this->routes,
            'permissions' => sortedUnique($this->permissions),
            'hooks' => sortedUnique($this->hooks),
            'event_listeners' => $this->eventListeners,
            'plugins' => (object) $plugins,
            'services' => sortedUnique($this->services),
            'blocks' => $this->blocks,
            'libraries' => $this->libraries,
            'templates' => sortedUnique($this->templates),
            'theme_files' => sortedUnique($this->themeFiles),
            'tests' => $tests,
            'config_entities' => $this->configEntities,
            'config_ignore' => sortedUnique($this->configIgnore),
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

function drupalRootPath(): string
{
    return rtrim((string) \Drupal::root(), '/');
}

function projectRootPath(): string
{
    $drupalRoot = drupalRootPath();
    $parent = dirname($drupalRoot);

    return is_file($parent . '/composer.json') ? $parent : $drupalRoot;
}

/**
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

        $constraints = array_map(strval(...), array_keys($type->getConstraints()));
        $types[$id] = [
            'id' => $id,
            'label' => (string) $type->getLabel(),
            'group' => $type instanceof ContentEntityTypeInterface ? 'content' : 'configuration',
            'provider' => $type->getProvider(),
            'bundle_of' => $type->getBundleOf(),
            'bundle_entity_type' => $type->getBundleEntityType(),
            'admin_permission' => is_string($type->getAdminPermission()) ? $type->getAdminPermission() : null,
            'class' => $type->getClass(),
            'validation_constraints' => sortedUnique($constraints),
        ];
    }

    ksort($types);

    return array_values($types);
}

/**
 * @param list<string> $customNames
 * @param array<string, list<string>> $workflowBundles "entity_type.bundle" => workflow IDs
 * @param array<string, Extension> $enabled
 * @param array<string, Route> $routes
 * @param array<string, string> $namespaces
 * @param array<string, string> $serviceOwners
 * @param array<string|int, mixed> $hookList
 *
 * @return list<array<string, mixed>>
 */
function bundles(
    array $customNames,
    array $workflowBundles,
    array $enabled,
    array $routes,
    array $namespaces,
    array $serviceOwners,
    array $hookList,
): array {
    $bundleInfo = \Drupal::service('entity_type.bundle.info');
    $fieldManager = \Drupal::service('entity_field.manager');
    $typedDataManager = \Drupal::service('typed_data_manager');
    assert(
        $bundleInfo instanceof EntityTypeBundleInfoInterface
        && $fieldManager instanceof EntityFieldManagerInterface
        && $typedDataManager instanceof TypedDataManagerInterface
    );

    $nodeAccessGrants = [];
    foreach (['node_grants', 'node_access_records'] as $hookName) {
        $implementations = $hookList[$hookName] ?? null;
        foreach (is_array($implementations) ? $implementations : [] as $module) {
            if (is_string($module) && '' !== $module) {
                $nodeAccessGrants[] = $module;
            }
        }
    }

    $nodeAccessGrants = sortedUnique($nodeAccessGrants);
    $configFactory = \Drupal::configFactory();

    $bundles = [];
    foreach (entityTypeManager()->getDefinitions() as $entityTypeId => $type) {
        if (!$type instanceof ContentEntityTypeInterface) {
            continue;
        }

        $bundleTypeId = $type->getBundleEntityType();
        $bundleType = null === $bundleTypeId ? null : entityTypeManager()->getDefinition($bundleTypeId, false);
        $provider = null === $bundleType ? $type->getProvider() : $bundleType->getProvider();
        $configPrefix = $bundleType instanceof ConfigEntityTypeInterface ? $bundleType->getConfigPrefix() : null;
        $entityConstraints = array_map(strval(...), array_keys($type->getConstraints()));
        $isAuditTarget = in_array($entityTypeId, DISGUISED_ENTITY_TYPES, true) || 'eck' === $type->getProvider();

        foreach ($bundleInfo->getBundleInfo($entityTypeId) as $bundle => $info) {
            $bundleName = (string) $bundle;
            $fields = [];
            $fieldDefinitions = $fieldManager->getFieldDefinitions($entityTypeId, $bundleName);
            foreach ($fieldDefinitions as $name => $field) {
                $fieldProvider = $field->getFieldStorageDefinition()->getProvider();
                if (!$field->getFieldStorageDefinition()->isBaseField() || in_array($fieldProvider, $customNames, true)) {
                    $fields[] = field((string) $name, $field);
                }
            }

            if (null === $bundleTypeId && [] === $fields && !in_array($type->getProvider(), $customNames, true)) {
                continue;
            }

            usort($fields, static fn(array $a, array $b): int => $a['name'] <=> $b['name']);

            $bundleClass = is_array($info) && is_string($info['class'] ?? null) ? $info['class'] : null;
            $constraints = $entityConstraints;
            try {
                $dataDefinition = $typedDataManager->createDataDefinition('entity:' . $entityTypeId . ':' . $bundleName);
                $constraints = array_merge($constraints, array_map(strval(...), array_keys($dataDefinition->getConstraints())));
            } catch (Throwable) {
                // Keep entity-type constraints when bundle typed-data definition is unavailable.
            }

            $bundleConfigName = null === $configPrefix ? null : $configPrefix . '.' . $bundleName;
            $storageAudit = $isAuditTarget
                ? bundleStorageAudit(
                    $entityTypeId,
                    $bundleName,
                    $bundleConfigName,
                    $fieldDefinitions,
                    $enabled,
                    $routes,
                    $namespaces,
                    $serviceOwners,
                    $nodeAccessGrants,
                    $configFactory,
                )
                : null;

            $key = $entityTypeId . '.' . $bundleName;
            $bundles[$key] = [
                'entity_type' => $entityTypeId,
                'bundle' => $bundleName,
                'label' => bundleLabel($info, $bundleName),
                'provider' => $provider,
                'config' => $bundleConfigName,
                'bundle_class' => $bundleClass,
                'validation_constraints' => sortedUnique($constraints),
                'fields' => $fields,
                'workflow' => $workflowBundles[$key] ?? [],
                'storage_audit' => $storageAudit,
            ];
        }
    }

    ksort($bundles);

    return array_values($bundles);
}

/**
 * Audits disguised-entity storage side effects for a bundle.
 *
 * @param array<string|int, FieldDefinitionInterface> $fieldDefinitions
 * @param array<string, Extension> $enabled
 * @param array<string, Route> $routes
 * @param array<string, string> $namespaces
 * @param array<string, string> $serviceOwners
 * @param list<string> $nodeAccessGrants
 *
 * @return array<string, mixed>
 */
function bundleStorageAudit(
    string $entityTypeId,
    string $bundleName,
    ?string $bundleConfigName,
    array $fieldDefinitions,
    array $enabled,
    array $routes,
    array $namespaces,
    array $serviceOwners,
    array $nodeAccessGrants,
    ConfigFactoryInterface $configFactory,
): array {
    $defaultStatus = null;
    if (isset($fieldDefinitions['status'])) {
        $defaultVal = $fieldDefinitions['status']->getDefaultValueLiteral();
        if (isset($defaultVal[0]) && is_array($defaultVal[0]) && array_key_exists('value', $defaultVal[0])) {
            $defaultStatus = (bool) $defaultVal[0]['value'];
        }
    }

    $newRevision = null;
    if (null !== $bundleConfigName) {
        $rawRevision = $configFactory->get($bundleConfigName)->get('new_revision');
        if (is_bool($rawRevision)) {
            $newRevision = $rawRevision;
        }
    }

    $canonicalRouteName = 'entity.' . $entityTypeId . '.canonical';
    $canonicalRoute = null;
    $canonicalPath = null;
    $canonicalOverridden = false;
    if (isset($routes[$canonicalRouteName])) {
        $route = $routes[$canonicalRouteName];
        $canonicalRoute = $canonicalRouteName;
        $canonicalPath = $route->getPath();
        $canonicalOverridden = null !== routeOwner(
            $canonicalRouteName,
            $route->getDefaults(),
            $route->getRequirements(),
            $namespaces,
            $serviceOwners,
        );
    }

    $standaloneMediaUrl = null;
    if ('media' === $entityTypeId) {
        $standaloneMediaUrl = (bool) $configFactory->get('media.settings')->get('standalone_url');
    }

    $contentTranslation = false;
    if (isset($enabled['content_translation'])) {
        $contentTranslation = (bool) $configFactory
            ->get('language.content_settings.' . $entityTypeId . '.' . $bundleName)
            ->get('third_party_settings.content_translation.enabled');
    }

    $jsonapiExposed = false;
    if (isset($enabled['jsonapi'])) {
        $jsonapiDisabled = (bool) $configFactory
            ->get('jsonapi_extras.jsonapi_resource_config.' . $entityTypeId . '--' . $bundleName)
            ->get('disabled');
        $jsonapiExposed = !$jsonapiDisabled;
    }

    $restExposed = false;
    if (isset($enabled['rest'])) {
        $restExposed = true === $configFactory
            ->get('rest.resource.entity.' . $entityTypeId)
            ->get('status');
    }

    $graphqlExposed = false;
    if (isset($enabled['graphql_compose'])) {
        $graphqlExposed = (bool) $configFactory
            ->get('graphql_compose.settings')
            ->get('entity_config.' . $entityTypeId . '.' . $bundleName . '.enabled');
    } elseif (isset($enabled['graphql'])) {
        $graphqlExposed = [] !== $configFactory->listAll('graphql.graphql_servers.');
    }

    return [
        'default_status' => $defaultStatus,
        'new_revision' => $newRevision,
        'canonical_route' => $canonicalRoute,
        'canonical_path' => $canonicalPath,
        'canonical_overridden' => $canonicalOverridden,
        'node_access_grants' => 'node' === $entityTypeId ? $nodeAccessGrants : [],
        'standalone_media_url' => $standaloneMediaUrl,
        'content_translation' => $contentTranslation,
        'exposure' => [
            'jsonapi' => $jsonapiExposed,
            'rest' => $restExposed,
            'graphql' => $graphqlExposed,
        ],
    ];
}

function bundleLabel(mixed $info, string $bundle): string
{
    $label = is_array($info) ? ($info['label'] ?? null) : null;

    return is_string($label) || $label instanceof Stringable ? (string) $label : $bundle;
}

/**
 * @return array<string, mixed>
 */
function field(string $name, FieldDefinitionInterface $field): array
{
    $storage = $field->getFieldStorageDefinition();
    $target = $field->getSetting('target_type');
    $handlerSettings = $field->getSetting('handler_settings');
    $targetBundles = [];
    if (is_array($handlerSettings) && is_array($handlerSettings['target_bundles'] ?? null)) {
        foreach ($handlerSettings['target_bundles'] as $bundleKey => $bundleVal) {
            if (is_string($bundleVal) && '' !== $bundleVal) {
                $targetBundles[] = $bundleVal;
            } elseif (is_string($bundleKey) && '' !== $bundleKey) {
                $targetBundles[] = $bundleKey;
            }
        }
    }

    $rawAllowed = $field->getSetting('allowed_values');
    $allowedValues = null;
    if (is_array($rawAllowed) && [] !== $rawAllowed) {
        $normalized = [];
        foreach ($rawAllowed as $key => $label) {
            if (is_scalar($label) || $label instanceof Stringable) {
                $normalized[(string) $key] = (string) $label;
            }
        }

        if ([] !== $normalized) {
            $allowedValues = $normalized;
        }
    }

    $defaultValue = $field->getDefaultValueLiteral();
    $constraints = array_map(strval(...), array_keys($field->getConstraints()));

    return [
        'name' => $name,
        'type' => $field->getType(),
        'required' => $field->isRequired(),
        'cardinality' => $storage->getCardinality(),
        'allowed_values' => $allowedValues,
        'default_value' => [] !== $defaultValue ? $defaultValue : null,
        'target_type' => is_string($target) ? $target : null,
        'target_bundles' => sortedUnique($targetBundles),
        'provider' => $storage->getProvider(),
        'constraints' => sortedUnique($constraints),
    ];
}

/**
 * @return array<string, string>
 */
function extractRouteDefaults(Route $route): array
{
    $defaults = [];
    foreach ($route->getDefaults() as $key => $value) {
        $key = (string) $key;
        if (in_array($key, ROUTE_DEFAULT_KEYS, true) && (is_string($value) || $value instanceof Stringable)) {
            $defaults[$key] = (string) $value;
        }
    }

    ksort($defaults);

    return $defaults;
}

/**
 * @return array<string, mixed>
 */
function extractRouteAccess(Route $route): array
{
    $access = [];
    foreach ($route->getRequirements() as $key => $value) {
        $key = (string) $key;
        if (str_starts_with($key, '_') && !in_array($key, NON_ACCESS_REQUIREMENTS, true)) {
            $access[$key] = $value;
        }
    }

    ksort($access);

    return $access;
}

/**
 * @return list<string>
 */
function extractRouteMethods(Route $route): array
{
    $methods = array_values(array_map(strtoupper(...), $route->getMethods()));

    return sortedUnique($methods);
}

/**
 * Scans a directory recursively for files matching a callback.
 *
 * @param callable(SplFileInfo, string): bool $matcher
 *
 * @return list<string>
 */
function scanRelativeFiles(string $baseDir, string $subDir, callable $matcher): array
{
    $targetDir = '' === $subDir ? $baseDir : $baseDir . '/' . $subDir;
    if (!is_dir($targetDir)) {
        return [];
    }

    $results = [];
    $prefixLen = strlen(rtrim($baseDir, '/')) + 1;
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($targetDir, RecursiveDirectoryIterator::SKIP_DOTS)
    );
    foreach ($iterator as $file) {
        if (!$file instanceof SplFileInfo || !$file->isFile()) {
            continue;
        }

        $relative = str_replace('\\', '/', substr($file->getPathname(), $prefixLen));
        if ($matcher($file, $relative)) {
            $results[] = $relative;
        }
    }

    return sortedUnique($results);
}

/**
 * Loads the compiled container definition from the Drupal kernel cache.
 *
 * @return array{services: array<string|int, mixed>, aliases: array<string|int, mixed>}
 */
function loadContainerDefinition(): array
{
    $kernel = \Drupal::service('kernel');
    $definition = method_exists($kernel, 'getCachedContainerDefinition')
        ? $kernel->getCachedContainerDefinition()
        : null;
    if (!is_array($definition) || !is_array($definition['services'] ?? null)) {
        throw new RuntimeException('Compiled container definition is unavailable from the Drupal kernel.');
    }

    return [
        'services' => $definition['services'],
        'aliases' => is_array($definition['aliases'] ?? null) ? $definition['aliases'] : [],
    ];
}

/**
 * Recursively collects service dependencies and nested private_service definitions.
 *
 * @param list<string> $deps
 * @param array<string, array{id: string, class: ?string, owner: ?string, parent: string}> $privateServices
 * @param array<string, list<string>> $serviceArgs
 * @param array<string, string> $namespaces
 * @param list<string> $customNames
 */
function collectServiceDependencies(
    mixed $value,
    string $parentServiceId,
    array &$deps,
    array &$privateServices,
    array &$serviceArgs,
    array $namespaces,
    array $customNames,
): void {
    if (is_string($value)) {
        if (str_starts_with($value, '@') && !str_starts_with($value, '@@')) {
            $ref = substr($value, 1);
            if (str_starts_with($ref, '?')) {
                $ref = substr($ref, 1);
            }

            if ('' !== $ref) {
                $deps[] = $ref;
            }
        }

        return;
    }

    if (is_array($value)) {
        foreach ($value as $item) {
            collectServiceDependencies($item, $parentServiceId, $deps, $privateServices, $serviceArgs, $namespaces, $customNames);
        }

        return;
    }

    if (!$value instanceof stdClass) {
        return;
    }

    $type = $value->type ?? null;
    if ('service' === $type || 'service_closure' === $type) {
        if (is_string($value->id ?? null) && '' !== $value->id) {
            $deps[] = $value->id;
        }

        return;
    }

    if ('private_service' === $type) {
        $rawPrivId = is_string($value->id ?? null) && '' !== $value->id ? $value->id : null;
        $privDef = is_array($value->value ?? null) ? $value->value : null;
        $privClass = is_array($privDef) && is_string($privDef['class'] ?? null) ? $privDef['class'] : null;

        $privId = $rawPrivId;
        if (null !== $rawPrivId && str_starts_with($rawPrivId, 'private__')) {
            $baseId = 'private:' . $parentServiceId . ':' . ($privClass ?? 'anonymous');
            $privId = $baseId;
            $suffix = 2;
            while (isset($privateServices[$privId])) {
                $privId = $baseId . '#' . $suffix;
                ++$suffix;
            }
        }

        if (null !== $privId) {
            $deps[] = $privId;
        }

        if (null !== $privId && null !== $privDef) {
            $privOwner = (null !== $privClass ? namespaceOwner($privClass, $namespaces) : null)
                ?? idOwner($privId, $customNames);
            $privateServices[$privId] = [
                'id' => $privId,
                'class' => $privClass,
                'owner' => $privOwner,
                'parent' => $parentServiceId,
            ];

            collectDefinitionDeps($privDef, $privId, $privateServices, $serviceArgs, $namespaces, $customNames);
        }

        return;
    }

    if ('raw' === $type) {
        // Raw values wrap literal strings/arrays that must not be parsed as @service references.
        return;
    }

    if ('iterator' === $type || 'collection' === $type) {
        collectServiceDependencies($value->value ?? null, $parentServiceId, $deps, $privateServices, $serviceArgs, $namespaces, $customNames);
    }
}

/**
 * Extracts service_args for one service definition across all reference-bearing keys.
 *
 * @param array<string|int, mixed> $serviceDef
 * @param array<string, array{id: string, class: ?string, owner: ?string, parent: string}> $privateServices
 * @param array<string, list<string>> $serviceArgs
 * @param array<string, string> $namespaces
 * @param list<string> $customNames
 */
function collectDefinitionDeps(
    array $serviceDef,
    string $serviceId,
    array &$privateServices,
    array &$serviceArgs,
    array $namespaces,
    array $customNames,
): void {
    $deps = [];
    foreach (SERVICE_DEF_ARG_KEYS as $key) {
        if (array_key_exists($key, $serviceDef)) {
            collectServiceDependencies($serviceDef[$key], $serviceId, $deps, $privateServices, $serviceArgs, $namespaces, $customNames);
        }
    }

    if ([] !== $deps) {
        $serviceArgs[$serviceId] = sortedUnique($deps);
    }
}

/**
 * Analyzes compiled container services, private services, service_args, and aliases.
 *
 * @param array{services: array<string|int, mixed>, aliases: array<string|int, mixed>} $definition
 * @param array<string, string> $namespaces
 * @param list<string> $customNames
 *
 * @return array{
 *   all_service_ids: list<string>,
 *   service_owners: array<string, string>,
 *   class_to_services: array<string, list<string>>,
 *   service_args: array<string, list<string>>,
 *   service_aliases: array<string, string>,
 *   private_services: list<array{id: string, class: ?string, owner: ?string, parent: string}>,
 * }
 */
function analyzeContainerServices(array $definition, array $namespaces, array $customNames): array
{
    $allServiceIds = [];
    $serviceOwners = [];
    $classToServices = [];
    $serviceArgs = [];
    $privateServices = [];

    foreach ($definition['services'] as $id => $service) {
        $id = (string) $id;
        $allServiceIds[] = $id;
        if (is_string($service)) {
            $serviceDef = @unserialize($service, ['allowed_classes' => [stdClass::class]]);
            if (false === $serviceDef && 'b:0;' !== $service) {
                throw new RuntimeException('Failed to deserialize compiled container service definition for ' . $id . '.');
            }
        } else {
            $serviceDef = $service;
        }

        if (!is_array($serviceDef)) {
            continue;
        }

        $class = is_string($serviceDef['class'] ?? null) ? $serviceDef['class'] : null;
        if (null !== $class && '' !== $class) {
            $classToServices[$class][] = $id;
        }

        $owner = namespaceOwner($class ?? $id, $namespaces) ?? idOwner($id, $customNames);
        if (null !== $owner) {
            $serviceOwners[$id] = $owner;
        }

        collectDefinitionDeps($serviceDef, $id, $privateServices, $serviceArgs, $namespaces, $customNames);
    }

    $serviceAliases = [];
    foreach ($definition['aliases'] as $alias => $target) {
        if (is_string($target) && '' !== $target) {
            $serviceAliases[(string) $alias] = $target;
        }
    }

    ksort($serviceArgs);
    ksort($serviceAliases);
    ksort($privateServices);

    return [
        'all_service_ids' => sortedUnique($allServiceIds),
        'service_owners' => $serviceOwners,
        'class_to_services' => $classToServices,
        'service_args' => $serviceArgs,
        'service_aliases' => $serviceAliases,
        'private_services' => array_values($privateServices),
    ];
}

/**
 * Merges declared service tags from *.services.yml with runtime-effective tags from live registries.
 *
 * @param array<string, Extension> $enabled
 * @param list<string> $allServiceIds
 * @param array<string, list<string>> $classToServices
 *
 * @return array<string, list<string>>
 */
function serviceTags(array $enabled, array $allServiceIds, array $classToServices): array
{
    $drupalRoot = drupalRootPath();
    /** @var array<string, list<string>> $tags */
    $tags = [];

    $serviceYamlFiles = [$drupalRoot . '/core/core.services.yml'];
    foreach ($enabled as $extName => $ext) {
        $extPath = $drupalRoot . '/' . $ext->getPath();
        $serviceYamlFiles[] = $extPath . '/' . $extName . '.services.yml';
        $serviceYamlFiles[] = $extPath . '/drush.services.yml';
    }

    foreach ($serviceYamlFiles as $filePath) {
        if (!is_file($filePath)) {
            continue;
        }

        $parsed = Yaml::decode((string) file_get_contents($filePath));
        if (!is_array($parsed) || !is_array($parsed['services'] ?? null)) {
            continue;
        }

        foreach ($parsed['services'] as $serviceId => $def) {
            $serviceId = (string) $serviceId;
            if ('_defaults' === $serviceId || '_instanceof' === $serviceId || !is_array($def)) {
                continue;
            }

            foreach (is_array($def['tags'] ?? null) ? $def['tags'] : [] as $tag) {
                if (is_array($tag) && is_string($tag['name'] ?? null) && '' !== $tag['name']) {
                    $tags[$serviceId][] = $tag['name'];
                } elseif (is_string($tag) && '' !== $tag) {
                    $tags[$serviceId][] = $tag;
                }
            }
        }
    }

    $container = \Drupal::getContainer();

    // 1. Event dispatcher.
    if ($container->has('event_dispatcher')) {
        $dispatcher = $container->get('event_dispatcher');
        if ($dispatcher instanceof EventDispatcherInterface) {
            foreach ($dispatcher->getListeners() as $listeners) {
                foreach (is_array($listeners) ? $listeners : [] as $listener) {
                    $class = is_array($listener) && is_object($listener[0] ?? null) ? $listener[0]::class : null;
                    if (null !== $class) {
                        foreach ($classToServices[$class] ?? [] as $serviceId) {
                            $tags[$serviceId][] = 'event_subscriber';
                        }
                    }
                }
            }
        }
    }

    // 2. Access manager.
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
                        if (is_string($serviceId) && '' !== $serviceId) {
                            $tags[$serviceId][] = 'access_check';
                        }
                    }
                }
            }
        }
    }

    // 3. Authentication collector.
    if ($container->has('authentication_collector')) {
        $collector = $container->get('authentication_collector');
        if ($collector instanceof AuthenticationCollectorInterface) {
            foreach ($collector->getSortedProviders() as $provider) {
                if (is_object($provider)) {
                    foreach ($classToServices[$provider::class] ?? [] as $serviceId) {
                        $tags[$serviceId][] = 'authentication_provider';
                    }
                }
            }
        }
    }

    // 4. Plugin managers.
    foreach ($allServiceIds as $serviceId) {
        if (str_starts_with($serviceId, 'plugin.manager.')) {
            $tags[$serviceId][] = 'plugin_manager';
        }
    }

    // 5. Logger channels and logger implementations.
    if ($container->has('logger.factory')) {
        $loggerFactory = $container->get('logger.factory');
        if (is_object($loggerFactory)) {
            $factoryRef = new ReflectionObject($loggerFactory);
            if ($factoryRef->hasProperty('loggers')) {
                $loggers = $factoryRef->getProperty('loggers')->getValue($loggerFactory);
                foreach (is_array($loggers) ? $loggers : [] as $priorityGroup) {
                    foreach (is_array($priorityGroup) ? $priorityGroup : [$priorityGroup] as $logger) {
                        if (is_object($logger)) {
                            foreach ($classToServices[$logger::class] ?? [] as $serviceId) {
                                $tags[$serviceId][] = 'logger';
                            }
                        }
                    }
                }
            }

            if ($factoryRef->hasProperty('channels')) {
                $channels = $factoryRef->getProperty('channels')->getValue($loggerFactory);
                foreach (is_array($channels) ? array_keys($channels) : [] as $channel) {
                    $channelServiceId = 'logger.channel.' . $channel;
                    if (in_array($channelServiceId, $allServiceIds, true)) {
                        $tags[$channelServiceId][] = 'logger_channel';
                    }
                }
            }
        }
    }

    // 6. Config override factory.
    $configFactory = \Drupal::configFactory();
    $configFactoryRef = new ReflectionObject($configFactory);
    if ($configFactoryRef->hasProperty('configFactoryOverrides')) {
        $overrides = $configFactoryRef->getProperty('configFactoryOverrides')->getValue($configFactory);
        foreach (is_array($overrides) ? $overrides : [] as $override) {
            if (is_object($override)) {
                foreach ($classToServices[$override::class] ?? [] as $serviceId) {
                    $tags[$serviceId][] = 'config.factory.override';
                }
            }
        }
    }

    foreach ($tags as $serviceId => $serviceTags) {
        $tags[$serviceId] = sortedUnique($serviceTags);
    }

    ksort($tags);

    return $tags;
}

/**
 * Collects custom extension code, assets, libraries, templates, blocks, and tests.
 *
 * @param array<string, Extension> $enabled
 * @param list<string> $customNames
 * @param array<string, Route> $routes
 * @param array<string, string> $namespaces
 * @param array<string, string> $entityRoutes
 * @param list<string> $allServiceIds
 * @param array<string, string> $serviceOwners
 * @param array<string|int, mixed> $hookList
 * @param array<string|int, mixed> $themeHookList
 * @param list<array{source: string, error: string, subdir: ?string}> $warnings
 *
 * @return list<array<string, mixed>>
 */
function customCode(
    array $enabled,
    array $customNames,
    array $routes,
    array $namespaces,
    array $entityRoutes,
    array $allServiceIds,
    array $serviceOwners,
    array $hookList,
    array $themeHookList,
    array &$warnings,
): array {
    $drupalRoot = drupalRootPath();
    /** @var array<string, CustomCode> $code */
    $code = [];
    foreach ($customNames as $name) {
        $ext = $enabled[$name] ?? null;
        $extAbsPath = null !== $ext ? $drupalRoot . '/' . $ext->getPath() : '';
        $code[$name] = new CustomCode($name, '' !== $extAbsPath && is_file($extAbsPath . '/package.json'));
    }

    $blockPluginOwners = [];
    $container = \Drupal::getContainer();
    foreach ($serviceOwners as $id => $owner) {
        if (isset($code[$owner])) {
            $code[$owner]->services[] = $id;
        }
    }

    foreach ($allServiceIds as $id) {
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

        $managerKey = substr($id, strlen('plugin.manager.'));
        foreach (is_array($definitions) ? $definitions : [] as $pluginId => $plugin) {
            $provider = is_array($plugin)
                ? ($plugin['provider'] ?? null)
                : (is_object($plugin) && method_exists($plugin, 'getProvider') ? $plugin->getProvider() : null);
            $pluginClass = is_array($plugin)
                ? ($plugin['class'] ?? null)
                : (is_object($plugin) && method_exists($plugin, 'getClass') ? $plugin->getClass() : null);
            if (is_string($provider) && isset($code[$provider])) {
                $code[$provider]->plugins[$managerKey][] = [
                    'id' => (string) $pluginId,
                    'class' => is_string($pluginClass) ? $pluginClass : null,
                ];
                if ('block' === $managerKey) {
                    $blockPluginOwners[(string) $pluginId] = $provider;
                }
            }
        }
    }

    foreach ($routes as $routeName => $route) {
        $owner = routeOwner($routeName, $route->getDefaults(), $route->getRequirements(), $namespaces, $serviceOwners)
            ?? entityRouteOwner($routeName, $entityRoutes);
        if (null === $owner) {
            continue;
        }

        $code[$owner]->routes[] = [
            'name' => (string) $routeName,
            'path' => $route->getPath(),
            'methods' => extractRouteMethods($route),
            'defaults' => extractRouteDefaults($route),
            'access' => extractRouteAccess($route),
        ];
    }

    // The user module is not on the autoloader outside a site, so the handler is not typed.
    $permissions = \Drupal::service('user.permissions');
    $definitions = method_exists($permissions, 'getPermissions') ? $permissions->getPermissions() : [];
    foreach (is_array($definitions) ? $definitions : [] as $permission => $permDef) {
        $provider = is_array($permDef) ? ($permDef['provider'] ?? null) : null;
        if (is_string($provider) && isset($code[$provider])) {
            $code[$provider]->permissions[] = (string) $permission;
        }
    }

    // Module hooks: hook_list is [hook => [identifier => module]].
    foreach ($hookList as $hook => $implementations) {
        foreach (is_array($implementations) ? $implementations : [] as $module) {
            if (is_string($module) && isset($code[$module])) {
                $code[$module]->hooks[] = (string) $hook;
            }
        }
    }

    // Theme hooks: theme_hook_list is [theme => [hook => [identifier => ...]]].
    foreach ($themeHookList as $theme => $hooksByName) {
        if (!is_string($theme) || !isset($code[$theme]) || !is_array($hooksByName)) {
            continue;
        }

        foreach ($hooksByName as $hook => $implementations) {
            if (is_array($implementations) && [] !== $implementations) {
                $code[$theme]->hooks[] = (string) $hook;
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

    // Placed block config entities owned by custom themes or custom block plugins.
    $configFactory = \Drupal::configFactory();
    foreach ($configFactory->listAll('block.block.') as $configName) {
        if (!is_string($configName)) {
            continue;
        }

        $data = $configFactory->get($configName)->getRawData();
        $theme = is_string($data['theme'] ?? null) ? $data['theme'] : '';
        $plugin = is_string($data['plugin'] ?? null) ? $data['plugin'] : '';
        $id = is_string($data['id'] ?? null) ? $data['id'] : substr($configName, strlen('block.block.'));
        $settings = is_array($data['settings'] ?? null) ? $data['settings'] : [];
        $label = is_string($settings['label'] ?? null) ? $settings['label'] : $id;
        $region = is_string($data['region'] ?? null) ? $data['region'] : '';
        $status = true === ($data['status'] ?? true);
        $visibility = is_array($data['visibility'] ?? null) ? array_map(strval(...), array_keys($data['visibility'])) : [];
        $blockRecord = [
            'id' => $id,
            'label' => $label,
            'theme' => $theme,
            'region' => $region,
            'plugin' => $plugin,
            'status' => $status,
            'config' => $configName,
            'visibility' => sortedUnique($visibility),
        ];

        $owners = [];
        if (isset($code[$theme])) {
            $owners[$theme] = true;
        }

        $pluginOwner = $blockPluginOwners[$plugin] ?? null;
        if (null !== $pluginOwner && isset($code[$pluginOwner])) {
            $owners[$pluginOwner] = true;
        }

        foreach (array_keys($owners) as $ownerName) {
            $code[$ownerName]->blocks[] = $blockRecord;
        }
    }

    // Asset libraries, Twig templates, theme files, and pre-classified extension tests.
    $libraryDiscovery = $container->has('library.discovery') ? $container->get('library.discovery') : null;
    foreach ($customNames as $name) {
        $ext = $enabled[$name] ?? null;
        if (null === $ext) {
            continue;
        }

        if ($libraryDiscovery instanceof LibraryDiscoveryInterface) {
            foreach ($libraryDiscovery->getLibrariesByExtension($name) as $libName => $libDef) {
                if (!is_array($libDef)) {
                    continue;
                }

                $css = [];
                foreach (is_array($libDef['css'] ?? null) ? $libDef['css'] : [] as $asset) {
                    if (is_array($asset) && is_string($asset['data'] ?? null)) {
                        $css[] = $asset['data'];
                    }
                }

                $js = [];
                foreach (is_array($libDef['js'] ?? null) ? $libDef['js'] : [] as $asset) {
                    if (is_array($asset) && is_string($asset['data'] ?? null)) {
                        $js[] = $asset['data'];
                    }
                }

                $deps = is_array($libDef['dependencies'] ?? null)
                    ? array_values(array_filter($libDef['dependencies'], is_string(...)))
                    : [];

                $code[$name]->libraries[] = [
                    'name' => (string) $libName,
                    'css' => sortedUnique($css),
                    'js' => sortedUnique($js),
                    'dependencies' => sortedUnique($deps),
                ];
            }
        }

        $extAbsPath = $drupalRoot . '/' . $ext->getPath();
        $code[$name]->templates = scanRelativeFiles(
            $extAbsPath,
            'templates',
            static fn(SplFileInfo $file): bool => str_ends_with($file->getFilename(), '.twig')
        );

        if ('theme' === $ext->getType()) {
            $themeFiles = [];
            foreach ([$name . '.theme', 'theme-settings.php', $name . '.breakpoints.yml', $name . '.layouts.yml'] as $candidate) {
                if (is_file($extAbsPath . '/' . $candidate)) {
                    $themeFiles[] = $candidate;
                }
            }

            $code[$name]->themeFiles = $themeFiles;
        }

        foreach (TEST_SUITES as $suite) {
            $code[$name]->tests[$suite] = scanRelativeFiles(
                $extAbsPath,
                'tests/src/' . $suite,
                static fn(SplFileInfo $file): bool => str_ends_with($file->getFilename(), 'Test.php')
            );
        }
    }

    return array_values(array_map(static fn(CustomCode $entry): array => $entry->toArray(), $code));
}

/**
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
 * @param array<string, Extension> $enabled
 *
 * @return array<string, list<string>>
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
 * @param array<string, Extension> $enabled
 * @param array<string, string> $contribByExt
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
 * @param array<string, string> $contribByExt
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
    }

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
 * Extracts bundle filters from a Views display's filters array.
 *
 * @param array<mixed> $filters
 * @param list<string> $viewBundles
 *
 * @return list<array{entity_type: ?string, bundles: list<string>}>
 */
function extractViewBundleFilters(array $filters, ?string $viewEntityType, array &$viewBundles): array
{
    $bundleFilters = [];
    foreach ($filters as $filter) {
        if (!is_array($filter)) {
            continue;
        }

        $pluginId = $filter['plugin_id'] ?? null;
        $field = $filter['field'] ?? null;
        if ('bundle' !== $pluginId && !in_array($field, ['type', 'bundle', 'vid'], true)) {
            continue;
        }

        $filterEntityType = is_string($filter['entity_type'] ?? null) ? $filter['entity_type'] : $viewEntityType;
        $values = is_array($filter['value'] ?? null) ? $filter['value'] : [];
        $bundles = [];
        foreach ($values as $key => $val) {
            $bundle = is_string($val) && '' !== $val ? $val : (is_string($key) && '' !== $key ? $key : null);
            if (null !== $bundle) {
                $bundles[] = $bundle;
                if (null !== $filterEntityType) {
                    $viewBundles[] = $filterEntityType . '.' . $bundle;
                }
            }
        }

        if ([] !== $bundles) {
            $bundleFilters[] = [
                'entity_type' => $filterEntityType,
                'bundles' => sortedUnique($bundles),
            ];
        }
    }

    return $bundleFilters;
}

/**
 * @return list<array<string, mixed>>
 */
function views(): array
{
    if (!entityTypeManager()->hasDefinition('view')) {
        return [];
    }

    $baseTableMap = [];
    foreach (entityTypeManager()->getDefinitions() as $entityTypeId => $type) {
        $baseTable = $type->getBaseTable();
        if (is_string($baseTable) && '' !== $baseTable) {
            $baseTableMap[$baseTable] = (string) $entityTypeId;
        }

        $dataTable = $type->getDataTable();
        if (is_string($dataTable) && '' !== $dataTable) {
            $baseTableMap[$dataTable] = (string) $entityTypeId;
        }
    }

    $factory = \Drupal::configFactory();
    $views = [];
    foreach ($factory->listAll('views.view.') as $configName) {
        if (!is_string($configName)) {
            continue;
        }

        $data = $factory->get($configName)->getRawData();
        $id = is_string($data['id'] ?? null) ? $data['id'] : substr($configName, strlen('views.view.'));
        $baseTable = is_string($data['base_table'] ?? null) ? $data['base_table'] : '';
        $viewEntityType = $baseTableMap[$baseTable] ?? null;

        $displays = [];
        $viewBundles = [];
        $rawDisplays = is_array($data['display'] ?? null) ? $data['display'] : [];
        $defaultDisplay = is_array($rawDisplays['default'] ?? null) ? $rawDisplays['default'] : [];
        $defaultOptions = is_array($defaultDisplay['display_options'] ?? null) ? $defaultDisplay['display_options'] : [];
        $defaultAccess = is_array($defaultOptions['access'] ?? null) ? sortAssociativeKeys($defaultOptions['access']) : null;
        $defaultBundleFilters = extractViewBundleFilters(
            is_array($defaultOptions['filters'] ?? null) ? $defaultOptions['filters'] : [],
            $viewEntityType,
            $viewBundles
        );

        foreach ($rawDisplays as $displayId => $displayData) {
            if (!is_array($displayData)) {
                continue;
            }

            $options = is_array($displayData['display_options'] ?? null) ? $displayData['display_options'] : [];
            $displayDefaults = is_array($options['defaults'] ?? null) ? $options['defaults'] : [];
            $path = is_string($options['path'] ?? null) && '' !== $options['path']
                ? '/' . ltrim($options['path'], '/')
                : null;

            $access = null;
            if (is_array($options['access'] ?? null)) {
                $access = sortAssociativeKeys($options['access']);
            } elseif ('default' !== (string) $displayId && true === ($displayDefaults['access'] ?? true)) {
                $access = $defaultAccess;
            }

            if (is_array($options['filters'] ?? null)) {
                $bundleFilters = extractViewBundleFilters($options['filters'], $viewEntityType, $viewBundles);
            } elseif ('default' !== (string) $displayId && true === ($displayDefaults['filters'] ?? true)) {
                $bundleFilters = $defaultBundleFilters;
            } else {
                $bundleFilters = [];
            }

            $displays[] = [
                'id' => (string) $displayId,
                'plugin' => is_string($displayData['display_plugin'] ?? null) ? $displayData['display_plugin'] : '',
                'title' => is_string($displayData['display_title'] ?? null) ? $displayData['display_title'] : null,
                'path' => $path,
                'access' => $access,
                'bundle_filters' => $bundleFilters,
            ];
        }

        usort($displays, static fn(array $a, array $b): int => $a['id'] <=> $b['id']);

        $views[] = [
            'id' => $id,
            'label' => is_string($data['label'] ?? null) ? $data['label'] : $id,
            'status' => true === ($data['status'] ?? true),
            'base_table' => $baseTable,
            'base_field' => is_string($data['base_field'] ?? null) ? $data['base_field'] : null,
            'entity_type' => $viewEntityType,
            'bundles' => sortedUnique($viewBundles),
            'displays' => $displays,
        ];
    }

    usort($views, static fn(array $a, array $b): int => $a['id'] <=> $b['id']);

    return $views;
}

/**
 * @return list<array<string, mixed>>
 */
function searchApiIndexes(): array
{
    if (!entityTypeManager()->hasDefinition('search_api_index')) {
        return [];
    }

    $bundleInfo = \Drupal::service('entity_type.bundle.info');
    assert($bundleInfo instanceof EntityTypeBundleInfoInterface);
    $factory = \Drupal::configFactory();
    $indexes = [];

    foreach ($factory->listAll('search_api.index.') as $configName) {
        if (!is_string($configName)) {
            continue;
        }

        $data = $factory->get($configName)->getRawData();
        $id = is_string($data['id'] ?? null) ? $data['id'] : substr($configName, strlen('search_api.index.'));
        $datasources = [];
        $indexBundles = [];

        $rawDatasources = is_array($data['datasource_settings'] ?? null) ? $data['datasource_settings'] : [];
        ksort($rawDatasources);
        foreach ($rawDatasources as $dsId => $dsSettings) {
            $dsId = (string) $dsId;
            $entityTypeId = str_starts_with($dsId, 'entity:') ? substr($dsId, strlen('entity:')) : null;
            $selectedBundles = [];
            if (null !== $entityTypeId && is_array($dsSettings) && is_array($dsSettings['bundles'] ?? null)) {
                $default = true === ($dsSettings['bundles']['default'] ?? true);
                $selected = is_array($dsSettings['bundles']['selected'] ?? null)
                    ? array_values(array_filter($dsSettings['bundles']['selected'], is_string(...)))
                    : [];

                if ($default) {
                    $allBundles = array_map(strval(...), array_keys($bundleInfo->getBundleInfo($entityTypeId)));
                    $selectedBundles = array_values(array_diff($allBundles, $selected));
                } else {
                    $selectedBundles = $selected;
                }
            }

            $selectedBundles = sortedUnique($selectedBundles);
            $datasources[$dsId] = [
                'entity_type' => $entityTypeId,
                'bundles' => $selectedBundles,
            ];

            if (null !== $entityTypeId) {
                foreach ($selectedBundles as $bundle) {
                    $indexBundles[] = $entityTypeId . '.' . $bundle;
                }
            }
        }

        $indexes[] = [
            'id' => $id,
            'label' => is_string($data['name'] ?? null) ? $data['name'] : $id,
            'status' => true === ($data['status'] ?? true),
            'server' => is_string($data['server'] ?? null) ? $data['server'] : null,
            'datasources' => (object) $datasources,
            'bundles' => sortedUnique($indexBundles),
        ];
    }

    usort($indexes, static fn(array $a, array $b): int => $a['id'] <=> $b['id']);

    return $indexes;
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

    usort($splits, static fn(array $a, array $b): int => $a['id'] <=> $b['id']);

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

/**
 * Collects all entity.{entity_type}.* routes regardless of owner.
 *
 * @param array<string, Route> $routes
 *
 * @return list<array<string, mixed>>
 */
function entityRoutes(array $routes): array
{
    $entityTypeIds = [];
    foreach (array_keys(entityTypeManager()->getDefinitions()) as $id) {
        $entityTypeIds[(string) $id] = true;
    }

    $result = [];
    foreach ($routes as $routeName => $route) {
        $routeName = (string) $routeName;
        if (!str_starts_with($routeName, 'entity.')) {
            continue;
        }

        $rest = substr($routeName, strlen('entity.'));
        $dot = strpos($rest, '.');
        if (false === $dot) {
            continue;
        }

        $entityTypeId = substr($rest, 0, $dot);
        if (!isset($entityTypeIds[$entityTypeId])) {
            continue;
        }

        $result[] = [
            'name' => $routeName,
            'path' => $route->getPath(),
            'entity_type' => $entityTypeId,
            'methods' => extractRouteMethods($route),
            'defaults' => extractRouteDefaults($route),
            'access' => extractRouteAccess($route),
        ];
    }

    usort($result, static fn(array $a, array $b): int => $a['name'] <=> $b['name']);

    return $result;
}

/**
 * Collects site-level PHP, Behat, Playwright, and Cypress tests under project root.
 *
 * @return array{php: list<string>, behat: list<string>, playwright: list<string>, cypress: list<string>}
 */
function siteTests(): array
{
    $projectRoot = projectRootPath();

    $php = scanRelativeFiles(
        $projectRoot,
        'tests',
        static fn(SplFileInfo $file): bool => str_ends_with($file->getFilename(), 'Test.php')
    );

    $behat = array_merge(
        scanRelativeFiles($projectRoot, 'features', static fn(SplFileInfo $file): bool => str_ends_with($file->getFilename(), '.feature')),
        scanRelativeFiles($projectRoot, 'tests', static fn(SplFileInfo $file): bool => str_ends_with($file->getFilename(), '.feature')),
    );

    $playwright = [];
    $hasPlaywrightConfig = [] !== glob($projectRoot . '/playwright.config.*');
    foreach (['tests/playwright', 'e2e', 'playwright'] as $dir) {
        if ($hasPlaywrightConfig || is_dir($projectRoot . '/' . $dir)) {
            array_push(
                $playwright,
                ...scanRelativeFiles(
                    $projectRoot,
                    $dir,
                    static fn(SplFileInfo $file): bool => 1 === preg_match('/\.(spec|test)\.(ts|js|mts|mjs|cts|cjs)$/', $file->getFilename())
                )
            );
        }
    }

    $cypress = [];
    $hasCypressConfig = [] !== glob($projectRoot . '/cypress.config.*') || is_file($projectRoot . '/cypress.json');
    if ($hasCypressConfig || is_dir($projectRoot . '/cypress')) {
        $cypress = scanRelativeFiles(
            $projectRoot,
            'cypress',
            static fn(SplFileInfo $file, string $relative): bool => (str_starts_with($relative, 'cypress/e2e/') || str_starts_with($relative, 'cypress/integration/'))
                && 1 === preg_match('/\.(cy\.)?(ts|js|mts|mjs)$/', $file->getFilename())
        );
    }

    return [
        'php' => sortedUnique($php),
        'behat' => sortedUnique($behat),
        'playwright' => sortedUnique($playwright),
        'cypress' => sortedUnique($cypress),
    ];
}

/**
 * Collects config dependencies with dependencies.enforced.* flattened into config, module, and theme.
 *
 * @param list<string> $configNames
 *
 * @return array<string, array{config: list<string>, module: list<string>, theme: list<string>}>
 */
function configDependencies(array $configNames): array
{
    $factory = \Drupal::configFactory();
    $dependencies = [];

    foreach ($configNames as $configName) {
        $raw = $factory->get($configName)->getRawData();
        $deps = $raw['dependencies'] ?? null;
        if (!is_array($deps)) {
            continue;
        }

        $enforced = is_array($deps['enforced'] ?? null) ? $deps['enforced'] : [];
        $flat = [];
        $hasAny = false;
        foreach (['config', 'module', 'theme'] as $key) {
            $direct = is_array($deps[$key] ?? null) ? array_values(array_filter($deps[$key], is_string(...))) : [];
            $forced = is_array($enforced[$key] ?? null) ? array_values(array_filter($enforced[$key], is_string(...))) : [];
            $merged = sortedUnique(array_merge($direct, $forced));
            $flat[$key] = $merged;
            if ([] !== $merged) {
                $hasAny = true;
            }
        }

        if ($hasAny) {
            $dependencies[$configName] = $flat;
        }
    }

    ksort($dependencies);

    return $dependencies;
}

/**
 * Captures non-custom routes altered by a custom access checker or custom permission.
 *
 * @param array<string, Route> $routes
 * @param array<string, string> $namespaces
 * @param array<string, string> $entityRoutes
 * @param array<string, string> $serviceOwners
 * @param list<string> $customNames
 * @param list<array<string, mixed>> $custom
 *
 * @return list<array<string, mixed>>
 */
function alteredAccessRoutes(
    array $routes,
    array $namespaces,
    array $entityRoutes,
    array $serviceOwners,
    array $customNames,
    array $custom,
): array {
    $customPermissions = [];
    foreach ($custom as $entry) {
        foreach (is_array($entry['permissions'] ?? null) ? $entry['permissions'] : [] as $perm) {
            if (is_string($perm) && '' !== $perm) {
                $customPermissions[$perm] = true;
            }
        }
    }

    $altered = [];
    foreach ($routes as $routeName => $route) {
        $owner = routeOwner($routeName, $route->getDefaults(), $route->getRequirements(), $namespaces, $serviceOwners)
            ?? entityRouteOwner($routeName, $entityRoutes);
        if (null !== $owner) {
            continue;
        }

        $matchedChecks = [];
        $accessChecks = $route->getOption('_access_checks');
        if (is_array($accessChecks)) {
            foreach ($accessChecks as $checkId) {
                if (!is_string($checkId) || '' === $checkId) {
                    continue;
                }

                if (isset($serviceOwners[$checkId]) || null !== idOwner($checkId, $customNames)) {
                    $matchedChecks[] = $checkId;
                    continue;
                }

                if ('access_check.custom' === $checkId) {
                    $customAccess = $route->getRequirement('_custom_access');
                    if (is_string($customAccess)) {
                        $serviceId = str_contains($customAccess, ':') ? explode(':', $customAccess, 2)[0] : $customAccess;
                        if (null !== namespaceOwner(ltrim($customAccess, '\\'), $namespaces) || isset($serviceOwners[$serviceId])) {
                            $matchedChecks[] = $customAccess;
                        }
                    }
                }
            }
        }

        $matchedPermissions = [];
        $permReq = $route->getRequirement('_permission');
        if (is_string($permReq) && '' !== $permReq) {
            $parts = preg_split('/[+,]/', $permReq);
            foreach (false !== $parts ? $parts : [] as $part) {
                $perm = trim($part);
                if ('' !== $perm && isset($customPermissions[$perm])) {
                    $matchedPermissions[] = $perm;
                }
            }
        }

        if ([] !== $matchedChecks || [] !== $matchedPermissions) {
            $altered[] = [
                'name' => $routeName,
                'path' => $route->getPath(),
                'methods' => extractRouteMethods($route),
                'access' => extractRouteAccess($route),
                'custom_access_checks' => sortedUnique($matchedChecks),
                'custom_permissions' => sortedUnique($matchedPermissions),
            ];
        }
    }

    usort($altered, static fn(array $a, array $b): int => $a['name'] <=> $b['name']);

    return $altered;
}

/**
 * Returns a sorted list of config names that have active runtime overrides.
 *
 * @param list<string> $configNames
 *
 * @return list<string>
 */
function configOverridden(array $configNames): array
{
    $factory = \Drupal::configFactory();
    $overridden = [];
    foreach ($factory->loadMultiple($configNames) as $name => $config) {
        if ($config->hasOverrides()) {
            $overridden[] = (string) $name;
        }
    }

    sort($overridden);

    return $overridden;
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

function main(): void
{
    $enabled = enabledExtensions();
    $extensions = extensions($enabled);
    $customNames = array_values(array_filter(array_column($extensions['custom'], 'name'), is_string(...)));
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

    $containerData = analyzeContainerServices(loadContainerDefinition(), $namespaces, $customNames);
    $serviceTags = serviceTags($enabled, $containerData['all_service_ids'], $containerData['class_to_services']);

    $keyValue = \Drupal::service('keyvalue');
    assert($keyValue instanceof KeyValueFactoryInterface);
    $hookDataStore = $keyValue->get('hook_data');
    $rawHookList = $hookDataStore->get('hook_list', []);
    $hookList = is_array($rawHookList) ? $rawHookList : [];
    $rawThemeHookList = $hookDataStore->get('theme_hook_list', []);
    $themeHookList = is_array($rawThemeHookList) ? $rawThemeHookList : [];

    $routeProvider = \Drupal::service('router.route_provider');
    assert($routeProvider instanceof RouteProviderInterface);
    /** @var array<string, Route> $routes */
    $routes = [];
    foreach ($routeProvider->getAllRoutes() as $routeName => $route) {
        $routes[(string) $routeName] = $route;
    }

    $workflows = workflows();
    $bundles = bundles($customNames, workflowBundles($workflows), $enabled, $routes, $namespaces, $containerData['service_owners'], $hookList);
    $roleData = roles();
    $roles = $roleData['roles'];
    $configNames = array_values(array_filter(\Drupal::configFactory()->listAll(), is_string(...)));
    sort($configNames);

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

    /** @var list<array{source: string, error: string, subdir: ?string}> $warnings */
    $warnings = [];
    $custom = customCode(
        $enabled,
        $customNames,
        $routes,
        $namespaces,
        $entityRoutes,
        $containerData['all_service_ids'],
        $containerData['service_owners'],
        $hookList,
        $themeHookList,
        $warnings,
    );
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
        'views' => views(),
        'search_api_indexes' => searchApiIndexes(),
        'core_config_entities' => (object) $discoveredEntities['core'],
        'config_splits' => configSplits(),
        'route_paths' => routePaths($routes),
        'entity_routes' => entityRoutes($routes),
        'altered_access_routes' => alteredAccessRoutes($routes, $namespaces, $entityRoutes, $containerData['service_owners'], $customNames, $custom),
        'service_args' => (object) $containerData['service_args'],
        'service_aliases' => (object) $containerData['service_aliases'],
        'service_tags' => (object) $serviceTags,
        'private_services' => $containerData['private_services'],
        'site_tests' => siteTests(),
        'config_names' => $configNames,
        'config_overridden' => configOverridden($configNames),
        'config_dependencies' => (object) configDependencies($configNames),
        'config_drift' => configDrift(),
        'warnings' => $warnings,
    ];

    echo json_encode($output, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), "\n";
}

main();
