<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

use App\Traits\BelongsToTenant;

class Product extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'tenant_id',
        'category_id',
        'name',
        'description',
        'price',
        'price_before',
        'price_after',
        'currency_prices',
        'price_tiers',
        'stock',
        'low_stock_threshold',
        'shipping_type',
        'image_url',
        'main_image_path',
        'sizes',
        'colors',
        'custom_variants',
        'variants_stock',
    ];

    protected $casts = [
        'price' => 'float',
        'price_before' => 'float',
        'price_after' => 'float',
        'currency_prices' => 'array',
        'price_tiers' => 'array',
        'sizes' => 'array',
        'colors' => 'array',
        'custom_variants' => 'array',
        'variants_stock' => 'array',
    ];

    protected $appends = ['image_display_url'];

    public static function resolveImageUrl(?string $path): ?string
    {
        if (!$path) return null;

        if (str_starts_with($path, 'data:image/') || str_starts_with($path, 'data:')) {
            return $path;
        }

        if (str_starts_with($path, 'http://') || str_starts_with($path, 'https://')) {
            return $path;
        }

        $cleanPath = ltrim($path, '/');

        if (str_starts_with($cleanPath, 'images/')) {
            return asset($cleanPath);
        }

        if (str_starts_with($cleanPath, 'storage/')) {
            return asset($cleanPath);
        }

        if (file_exists(public_path($cleanPath))) {
            return asset($cleanPath);
        }

        if (file_exists(public_path('images/' . $cleanPath))) {
            return asset('images/' . $cleanPath);
        }

        if (file_exists(public_path('images/products/' . $cleanPath))) {
            return asset('images/products/' . $cleanPath);
        }

        return asset('storage/' . $cleanPath);
    }

    public static function extractColorNames(mixed $colors): array
    {
        if (is_string($colors)) {
            $decoded = json_decode($colors, true);
            $colors = is_array($decoded) ? $decoded : [];
        }
        if (!is_array($colors)) {
            return [];
        }

        $names = [];
        foreach ($colors as $item) {
            if (is_string($item)) {
                $name = trim($item);
            } elseif (is_array($item)) {
                $name = trim((string) ($item['name'] ?? $item['label'] ?? $item['color'] ?? ''));
            } elseif (is_object($item)) {
                $name = trim((string) ($item->name ?? $item->label ?? $item->color ?? ''));
            } else {
                $name = '';
            }
            if ($name !== '' && !in_array($name, $names, true)) {
                $names[] = $name;
            }
        }

        return $names;
    }

    public static function extractColorImagePaths(mixed $colors): array
    {
        if (is_string($colors)) {
            $decoded = json_decode($colors, true);
            $colors = is_array($decoded) ? $decoded : [];
        }
        if (!is_array($colors)) {
            return [];
        }

        $paths = [];
        foreach ($colors as $item) {
            $img = null;
            if (is_array($item)) {
                $img = $item['image'] ?? $item['image_path'] ?? null;
            } elseif (is_object($item)) {
                $img = $item->image ?? $item->image_path ?? null;
            }
            if (is_string($img)) {
                $clean = trim($img);
                if ($clean !== '' && !in_array($clean, $paths, true)) {
                    $paths[] = $clean;
                }
            }
        }

        return $paths;
    }

    public static function extractCustomVariantValueNames(mixed $values): array
    {
        if (is_string($values)) {
            $decoded = json_decode($values, true);
            $values = is_array($decoded) ? $decoded : [];
        }
        if (!is_array($values)) {
            return [];
        }

        $names = [];
        foreach ($values as $item) {
            if (is_string($item) || is_numeric($item)) {
                $name = trim((string) $item);
            } elseif (is_array($item)) {
                $name = trim((string) ($item['name'] ?? $item['label'] ?? $item['value'] ?? ''));
            } elseif (is_object($item)) {
                $name = trim((string) ($item->name ?? $item->label ?? $item->value ?? ''));
            } else {
                $name = '';
            }
            if ($name !== '' && !in_array($name, $names, true)) {
                $names[] = $name;
            }
        }

        return $names;
    }

    public static function extractCustomVariantImagePaths(mixed $customVariants): array
    {
        if (is_string($customVariants)) {
            $decoded = json_decode($customVariants, true);
            $customVariants = is_array($decoded) ? $decoded : [];
        }
        if (!is_array($customVariants)) {
            return [];
        }

        $paths = [];
        foreach ($customVariants as $variant) {
            if (is_object($variant)) {
                $variant = (array) $variant;
            }
            if (!is_array($variant)) {
                continue;
            }
            $values = $variant['values'] ?? [];
            if (is_string($values)) {
                $values = json_decode($values, true) ?: [];
            }
            if (!is_array($values)) {
                continue;
            }
            foreach ($values as $item) {
                $img = null;
                if (is_array($item)) {
                    $img = $item['image'] ?? $item['image_path'] ?? null;
                } elseif (is_object($item)) {
                    $img = $item->image ?? $item->image_path ?? null;
                }
                if (is_string($img)) {
                    $clean = trim($img);
                    if ($clean !== '' && !in_array($clean, $paths, true)) {
                        $paths[] = $clean;
                    }
                }
            }
        }

        return $paths;
    }

    public static function normalizeColorsForOutput(mixed $colors): array
    {
        if (is_string($colors)) {
            $decoded = json_decode($colors, true);
            $colors = is_array($decoded) ? $decoded : [];
        }
        if (!is_array($colors)) {
            return [];
        }

        $result = [];
        foreach ($colors as $item) {
            if (is_string($item) || is_numeric($item)) {
                $name = trim((string) $item);
                if ($name !== '') {
                    $result[] = ['name' => $name, 'image' => null];
                }
            } elseif (is_array($item)) {
                $name = trim((string) ($item['name'] ?? $item['label'] ?? $item['color'] ?? ''));
                $img = $item['image'] ?? $item['image_path'] ?? null;
                if ($name !== '') {
                    $result[] = [
                        'name' => $name,
                        'image' => (is_string($img) && trim($img) !== '') ? static::resolveImageUrl(trim($img)) : null,
                    ];
                }
            } elseif (is_object($item)) {
                $name = trim((string) ($item->name ?? $item->label ?? $item->color ?? ''));
                $img = $item->image ?? $item->image_path ?? null;
                if ($name !== '') {
                    $result[] = [
                        'name' => $name,
                        'image' => (is_string($img) && trim($img) !== '') ? static::resolveImageUrl(trim($img)) : null,
                    ];
                }
            }
        }

        return array_values($result);
    }

    public static function normalizeCustomVariantsForOutput(mixed $customVariants): array
    {
        if (is_string($customVariants)) {
            $decoded = json_decode($customVariants, true);
            $customVariants = is_array($decoded) ? $decoded : [];
        }
        if (!is_array($customVariants)) {
            return [];
        }

        $result = [];
        foreach ($customVariants as $variant) {
            if (is_object($variant)) {
                $variant = (array) $variant;
            }
            if (!is_array($variant)) {
                continue;
            }
            $vName = trim((string) ($variant['name'] ?? ''));
            $rawVals = $variant['values'] ?? [];
            if (is_string($rawVals)) {
                $rawVals = json_decode($rawVals, true) ?: [];
            }
            if ($vName === '' || !is_array($rawVals)) {
                continue;
            }

            $values = [];
            foreach ($rawVals as $item) {
                if (is_string($item) || is_numeric($item)) {
                    $name = trim((string) $item);
                    if ($name !== '') {
                        $values[] = ['name' => $name, 'image' => null];
                    }
                } elseif (is_array($item)) {
                    $name = trim((string) ($item['name'] ?? $item['label'] ?? $item['value'] ?? ''));
                    $img = $item['image'] ?? $item['image_path'] ?? null;
                    if ($name !== '') {
                        $values[] = [
                            'name' => $name,
                            'image' => (is_string($img) && trim($img) !== '') ? static::resolveImageUrl(trim($img)) : null,
                        ];
                    }
                } elseif (is_object($item)) {
                    $name = trim((string) ($item->name ?? $item->label ?? $item->value ?? ''));
                    $img = $item->image ?? $item->image_path ?? null;
                    if ($name !== '') {
                        $values[] = [
                            'name' => $name,
                            'image' => (is_string($img) && trim($img) !== '') ? static::resolveImageUrl(trim($img)) : null,
                        ];
                    }
                }
            }

            if (!empty($values)) {
                $result[] = [
                    'name' => $vName,
                    'values' => $values,
                ];
            }
        }

        return array_values($result);
    }

    public function getColorsAttribute($value)
    {
        $colors = is_string($value) ? json_decode($value, true) : $value;
        if (!is_array($colors)) {
            return $colors;
        }

        return array_map(function ($c) {
            if (is_array($c) && !empty($c['image'])) {
                $c['image'] = static::resolveImageUrl($c['image']);
            }
            return $c;
        }, $colors);
    }

    public function getCustomVariantsAttribute($value)
    {
        $variants = is_string($value) ? json_decode($value, true) : $value;
        if (!is_array($variants)) {
            return $variants;
        }

        return array_map(function ($variant) {
            if (!is_array($variant) || !isset($variant['values']) || !is_array($variant['values'])) {
                return $variant;
            }
            $variant['values'] = array_map(function ($v) {
                if (is_array($v) && !empty($v['image'])) {
                    $v['image'] = static::resolveImageUrl($v['image']);
                }
                return $v;
            }, $variant['values']);
            return $variant;
        }, $variants);
    }

    public function getImageDisplayUrlAttribute()
    {
        $path = $this->main_image_path ?: $this->image_url;
        if (!$path) {
            if ($this->relationLoaded('images') && $this->images->isNotEmpty()) {
                $path = $this->images->first()?->image_path;
            } elseif ($this->exists) {
                $path = $this->images()->value('image_path');
            }
        }
        if (!$path) {
            $colorImgs = static::extractColorImagePaths($this->colors);
            if (!empty($colorImgs)) {
                $path = $colorImgs[0];
            }
        }
        if (!$path) {
            $cvImgs = static::extractCustomVariantImagePaths($this->custom_variants);
            if (!empty($cvImgs)) {
                $path = $cvImgs[0];
            }
        }
        return static::resolveImageUrl($path);
    }

    public function category()
    {
        return $this->belongsTo(Category::class);
    }

    public function images()
    {
        return $this->hasMany(ProductImage::class);
    }

    public function stockMovements()
    {
        return $this->hasMany(StockMovement::class);
    }

    public function upsells()
    {
        return $this->belongsToMany(Product::class, 'product_recommendations', 'product_id', 'recommended_id')
            ->wherePivot('type', 'upsell')
            ->withPivot('type')
            ->withTimestamps();
    }

    protected static function booted()
    {
        static::saving(function ($product) {
            if (!empty($product->variants_stock)) {
                $variants = is_array($product->variants_stock)
                    ? $product->variants_stock
                    : (is_string($product->variants_stock) ? json_decode($product->variants_stock, true) : []);
                if (is_array($variants) && count($variants) > 0) {
                    $product->stock = array_reduce($variants, function ($sum, $v) {
                        return $sum + (int) ($v['qty'] ?? 0);
                    }, 0);
                }
            }
        });

        static::saved(function ($product) {
            if ($product->tenant_id) {
                \App\Services\CacheService::invalidateDashboardStats($product->tenant_id);
            }
            \Illuminate\Support\Facades\Cache::forget('admin_dashboard_stats');
        });

        static::deleted(function ($product) {
            if ($product->tenant_id) {
                \App\Services\CacheService::invalidateDashboardStats($product->tenant_id);
            }
            \Illuminate\Support\Facades\Cache::forget('admin_dashboard_stats');
        });
    }

    public function crossSells()
    {
        return $this->belongsToMany(Product::class, 'product_recommendations', 'product_id', 'recommended_id')
            ->wherePivot('type', 'cross-sell')
            ->withPivot('type')
            ->withTimestamps();
    }

    /**
     * تقليل كمية variant محدد من variants_stock + تقليل stock الإجمالي
     */
    public function decrementVariantStock(int $qty, ?string $size = null, ?string $color = null, array $options = []): void
    {
        // 1) خصم من الإجمالي
        $this->decrement('stock', $qty);

        // 2) خصم من variants_stock إن وُجد
        $variantsStock = $this->variants_stock;
        if (!is_array($variantsStock) || empty($variantsStock)) {
            return;
        }

        $hasSize  = !empty($size);
        $hasColor = !empty($color);
        $hasOpts  = !empty($options);

        if (!$hasSize && !$hasColor && !$hasOpts) {
            return;
        }

        foreach ($variantsStock as &$row) {
            $matchSize  = !$hasSize  || (($row['size']  ?? null) === $size);
            $matchColor = !$hasColor || (($row['color'] ?? null) === $color);
            $matchOpts  = true;
            if ($hasOpts) {
                $rowOpts = $row['options'] ?? [];
                foreach ($options as $k => $v) {
                    if (($rowOpts[$k] ?? null) !== $v) { $matchOpts = false; break; }
                }
            }
            if ($matchSize && $matchColor && $matchOpts) {
                $row['qty'] = max(0, (int)($row['qty'] ?? 0) - $qty);
                break;
            }
        }
        unset($row);
        $this->variants_stock = $variantsStock;
        $this->save();
    }

    /**
     * زيادة كمية variant محدد في variants_stock + زيادة stock الإجمالي
     */
    public function incrementVariantStock(int $qty, ?string $size = null, ?string $color = null, array $options = []): void
    {
        // 1) زيادة في الإجمالي
        $this->increment('stock', $qty);

        // 2) زيادة في variants_stock إن وُجد
        $variantsStock = $this->variants_stock;
        if (!is_array($variantsStock) || empty($variantsStock)) {
            return;
        }

        $hasSize  = !empty($size);
        $hasColor = !empty($color);
        $hasOpts  = !empty($options);

        if (!$hasSize && !$hasColor && !$hasOpts) {
            return;
        }

        foreach ($variantsStock as &$row) {
            $matchSize  = !$hasSize  || (($row['size']  ?? null) === $size);
            $matchColor = !$hasColor || (($row['color'] ?? null) === $color);
            $matchOpts  = true;
            if ($hasOpts) {
                $rowOpts = $row['options'] ?? [];
                foreach ($options as $k => $v) {
                    if (($rowOpts[$k] ?? null) !== $v) { $matchOpts = false; break; }
                }
            }
            if ($matchSize && $matchColor && $matchOpts) {
                $row['qty'] = (int)($row['qty'] ?? 0) + $qty;
                break;
            }
        }
        unset($row);
        $this->variants_stock = $variantsStock;
        $this->save();
    }

    /**
     * Get product price converted (or custom-set) in the requested currency.
     */
    public function getPriceInCurrency(string $currency, ?Tenant $tenant = null, string $field = 'price'): float
    {
        return app(\App\Services\CurrencyService::class)->getProductPrice($this, $currency, $tenant, $field);
    }

    /**
     * Get formatted product price in the requested currency.
     */
    public function getFormattedPriceInCurrency(string $currency, ?Tenant $tenant = null, bool $withHtmlSymbol = false, string $field = 'price'): string
    {
        $currencyService = app(\App\Services\CurrencyService::class);
        $amount = $currencyService->getProductPrice($this, $currency, $tenant, $field);

        return $currencyService->format($amount, $currency, $withHtmlSymbol);
    }
}
