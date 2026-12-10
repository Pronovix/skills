---
name: drupal-cacheability
description: Drupal cacheability. Use for domain models and collections, access checkers, param converters, render arrays, responses, or cache variation and invalidation testing.
---

Apply every rule for the layers you touch.

## Encapsulation (`CacheableDependencyInterface`)

1. **Domain models, collections, and not-found exceptions**: Implement `CacheableDependencyInterface` on domain entities, read models, user/session contexts, collection DTOs, and domain not-found exceptions whose scope invalidates cached 403/404 responses.
2. **Clone and enrich in the constructor**: Accept `?CacheableDependencyInterface $cacheability = NULL`, clone via `CacheableMetadata::createFromObject()`, attach intrinsic or scope tags (e.g., `<prefix>:{id}`, `<prefix>_tenant:{tenantId}`) and data-level contexts (`user`, `user.roles`, config/entity dependencies), and delegate the interface getters to `readonly CacheableDependencyInterface $cacheability`:

   ```php
   final readonly class Item implements CacheableDependencyInterface {

     public CacheableDependencyInterface $cacheability;

     public function __construct(
       public string $id,
       ?CacheableDependencyInterface $cacheability = NULL,
     ) {
       $metadata = CacheableMetadata::createFromObject($cacheability ?? new CacheableMetadata());
       $metadata->addCacheTags(["my_item:{$this->id}"]);
       $this->cacheability = $metadata;
     }

     public function getCacheContexts(): array { return $this->cacheability->getCacheContexts(); }
     public function getCacheTags(): array { return $this->cacheability->getCacheTags(); }
     public function getCacheMaxAge(): int { return $this->cacheability->getCacheMaxAge(); }

   }
   ```

3. **Scope collections to the list**: Attach only list/scope tags and query contexts to a collection DTO; keep item metadata on each child item.

## Bubbling (`CacheableMetadata`)

1. **Accumulate in a local `$cacheability`**: Initialize `new CacheableMetadata()` (or `CacheableMetadata::createFromObject($seed)`) at method entry and pass it to helpers that evaluate dependencies. Add every evaluated condition, context (including presentation contexts like `url.query_args:*`), access result, collection, and rendered item (`$cacheability->addCacheableDependency($item)` inside the render loop).
2. **Attach `$cacheability` on every exit path**:
   - **Access checkers**: Return `AccessResult::*()->addCacheableDependency($cacheability)` on every `allowed()`, `forbidden()`, and `neutral()` exit path.
   - **Param converters**: Pass merged `$cacheability` into the upcast model on return, and into `CacheableNotFoundHttpException($cacheability, ...)` or `CacheableAccessDeniedHttpException($cacheability, ...)` when throwing.
   - **Responses**: Return a `CacheableResponseInterface` (`CacheableJsonResponse`, `LocalRedirectResponse`, `TrustedRedirectResponse`) and call `$response->addCacheableDependency($cacheability)` (plus any `GeneratedUrl` from `$url->toString(TRUE)`).
   - **Render arrays (controllers, forms, blocks, hooks)**: Call `$cacheability->applyTo($build)` before every `return $build` (early guards, empty states, caught-exception fallbacks, and the primary response), or `CacheableMetadata::createFromRenderArray($build)->...->applyTo($build)` when altering existing render arrays:

     ```php
     $access = $this->accessChecker->checkAccess($currentUser);
     $cacheability = CacheableMetadata::createFromObject($access);

     if (!$access->isAllowed()) {
       $build = ['#markup' => $this->t('Access is restricted.')];
       $cacheability->applyTo($build);
       return $build;
     }

     try {
       $collection = $this->useCase->execute();
       $cacheability->addCacheableDependency($collection);
       $cacheability->addCacheContexts(['url.query_args:page']);

       $items = [];
       foreach ($collection->items as $item) {
         $cacheability->addCacheableDependency($item);
         $items[] = ['#markup' => $item->name];
       }
     }
     catch (\Exception) {
       $build = ['#markup' => $this->t('Unable to load items at this time.')];
       $cacheability->applyTo($build);
       return $build;
     }

     $build = ['#theme' => 'item_list', '#items' => $items];
     $cacheability->applyTo($build);
     return $build;
     ```

## Verification

Verify cacheable routes and dynamic caching with multi-step sequences:

1. **Assert cacheability contract**: On cacheable routes—including cached `403`/`404` responses—assert expected `X-Drupal-Cache-Tags`, `X-Drupal-Cache-Contexts`, and `X-Drupal-Cache-Max-Age`.
2. **Context variation**: When testing variation across a cache context:
   - Request Variant A; assert initial output and `MISS` (via `X-Drupal-Dynamic-Cache` or `X-Drupal-Cache`).
   - Request Variant B (different context value); assert Variant B output and a fresh `MISS`.
   - Re-request Variant A; assert Variant A output and a `HIT`, proving both variants coexist in cache without overwriting or bypassing.
3. **Tag invalidation**: When testing invalidation triggered by UI actions, entity/config saves, or manual tag invalidation:
   - **Populate**: Request initial state; assert initial output and cacheability headers.
   - **Prove cached**:
     - *Atomic state changes (UI actions, entity/config saves)*: Re-request before mutating; assert a cache `HIT`.
     - *Separable mutations (site settings, external storage, manual invalidation)*: Mutate state without invalidating; re-request and assert stale output persists.
   - **Invalidate & verify fresh**: Trigger the action or call `CacheTagsInvalidatorInterface::invalidateTags()`; re-request and assert updated output and renewed cache headers.
