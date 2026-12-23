<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| What a copy of the shop's content may take out of the server
|--------------------------------------------------------------------------
|
| The single declaration read by `mercatura:content-tables`, and through it by
| the scripts that copy an installation (deploy/pull-staging.sh). Every table
| must be in one of these lists: with one that is in none, the command fails
| and nothing is copied, and ContentTablesTest fails as soon as the migration
| is written. A new table with personal data is therefore left out by choice,
| and a forgotten one stops the copy instead of travelling with it.
|
| Exact names. Patterns only for *_outbox, never copied, and for a connector's
| raw_* and meta_*_categories tables, which hold supplier feeds by contract
| (ARCHITECTURE §13).
|
*/

return [

    // Rows of people, or that point to them, and rows that may carry their data
    // in a payload (queues, outboxes, tokens): only the structure is copied.
    'structure_only' => [
        'users', 'customers', 'customer_addresses',
        'orders', 'order_items', 'order_item_articles', 'order_item_customizations', 'order_item_extras',
        'quotations', 'quotations_items',
        'messages', 'consents',
        'subscriptions', 'subscription_items',
        'model_has_roles', 'model_has_permissions',
        'password_reset_tokens', 'personal_access_tokens', 'sessions',
        'jobs', 'failed_jobs', 'job_batches', 'cache', 'cache_locks', '*_outbox',
    ],

    // Copied for these rows only: `media` also holds the files of orders and messages.
    'filtered' => [
        'media' => ['model_type' => [App\Models\ProductVariant::class]],
    ],

    // Catalogue, content, rules and supplier data.
    'copied' => [
        'products', 'products_variants', 'products_variants_attributes', 'products_variants_future_stocks', 'products_variants_prices',
        'product_attributes', 'product_colors', 'product_colors_families', 'product_colors_families_colors', 'product_markups', 'product_size_types', 'product_sizes',
        'brands', 'brand_logo', 'categories', 'categories_import_aliases', 'category_product',
        'customizations', 'customization_areas', 'customization_options', 'customization_tiers',
        'blog_articles', 'blog_article_tag', 'blog_tags', 'pages', 'pages_contents', 'content_home_slides', 'content_home_tiles',
        'roles', 'permissions', 'role_has_permissions',
        'normalized_products', 'normalized_products_variants', 'normalized_products_variants_colors', 'normalized_products_variants_future_stocks',
        'normalized_products_variants_images', 'normalized_products_variants_prices', 'normalized_tiers_rules',
        'meta_categories', 'meta_categories_associations', 'meta_colors', 'meta_family_colors', 'meta_sizes', 'meta_*_categories',
        'raw_*', 'legacy_redirects', 'legacy_stock_export', 'import_logs', 'migrations',
    ],

];
