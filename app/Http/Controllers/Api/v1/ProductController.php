<?php

namespace App\Http\Controllers\Api\v1;

use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\Product;
use App\Models\StockMovement;
use App\Services\WebhookSender;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\Rule;

class ProductController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $tenant = $request->attributes->get('tenant');
        $search = trim((string) ($request->input('search') ?? $request->input('q') ?? ''));
        $perPage = min(100, max(1, (int) $request->input('per_page', 20)));

        $products = Product::where('tenant_id', $tenant->id)
            ->with(['category', 'images'])
            ->when($search !== '', function ($q) use ($search) {
                $q->where(function ($sub) use ($search) {
                    $sub->where('name', 'like', "%{$search}%")
                        ->orWhere('description', 'like', "%{$search}%");
                });
            })
            ->when($request->filled('category_id'), function ($q) use ($request) {
                $q->where('category_id', (int) $request->input('category_id'));
            })
            ->latest()
            ->paginate($perPage);

        return response()->json([
            'success' => true,
            'data' => $products->items(),
            'meta' => [
                'total' => $products->total(),
                'per_page' => $products->perPage(),
                'current_page' => $products->currentPage(),
                'last_page' => $products->lastPage(),
            ],
        ]);
    }

    public function show(Request $request, $id): JsonResponse
    {
        $tenant = $request->attributes->get('tenant');
        $product = Product::where('tenant_id', $tenant->id)
            ->with(['category', 'images', 'upsells', 'crossSells'])
            ->findOrFail($id);

        return response()->json(['success' => true, 'data' => $product]);
    }

    public function store(Request $request): JsonResponse
    {
        $tenant = $request->attributes->get('tenant');

        $validated = $this->validateProductPayload($request, $tenant->id, isUpdate: false);
        $data = $this->buildProductData($request, $validated, $tenant->id, isUpdate: false);

        $product = Product::create($data);

        if ($product->stock > 0) {
            StockMovement::create([
                'tenant_id'   => $tenant->id,
                'product_id'  => $product->id,
                'quantity'    => $product->stock,
                'type'        => 'in',
                'description' => 'المخزون الابتدائي للمنتج عبر API',
            ]);
        }

        try {
            WebhookSender::trigger('product.created', $product->toArray(), $product->tenant_id);
        } catch (\Throwable $e) {
            // لا نوقف العملية بسبب فشل Webhook خارجي
        }

        return response()->json([
            'success' => true,
            'message' => 'تم إضافة المنتج بنجاح.',
            'data'    => $product->fresh(['category', 'images']),
        ], 201);
    }

    public function update(Request $request, $id): JsonResponse
    {
        $tenant = $request->attributes->get('tenant');
        $product = Product::where('tenant_id', $tenant->id)->findOrFail($id);

        $validated = $this->validateProductPayload($request, $tenant->id, isUpdate: true);
        $data = $this->buildProductData($request, $validated, $tenant->id, isUpdate: true);

        $oldStock = (int) $product->stock;
        $product->update($data);
        $product->refresh();

        if ($oldStock !== (int) $product->stock) {
            $diff = (int) $product->stock - $oldStock;
            StockMovement::create([
                'tenant_id'   => $tenant->id,
                'product_id'  => $product->id,
                'quantity'    => abs($diff),
                'type'        => 'adjustment',
                'description' => "تعديل المخزون عبر API (من {$oldStock} إلى {$product->stock})",
            ]);
        }

        return response()->json([
            'success' => true,
            'message' => 'تم تحديث المنتج بنجاح.',
            'data'    => $product->fresh(['category', 'images']),
        ]);
    }

    public function destroy(Request $request, $id): JsonResponse
    {
        $tenant = $request->attributes->get('tenant');
        $product = Product::where('tenant_id', $tenant->id)->findOrFail($id);
        $product->delete();

        return response()->json(['success' => true, 'message' => 'تم حذف المنتج بنجاح.']);
    }

    protected function validateProductPayload(Request $request, int $tenantId, bool $isUpdate): array
    {
        $reqRule = $isUpdate ? 'sometimes' : 'required';

        return $request->validate([
            'name'                => "{$reqRule}|string|max:255",
            'description'         => 'nullable|string',
            'price'               => $isUpdate ? 'sometimes|numeric|min:0' : 'required_without:price_after|numeric|min:0',
            'price_after'         => $isUpdate ? 'sometimes|numeric|min:0' : 'required_without:price|numeric|min:0',
            'price_before'        => 'nullable|numeric|min:0',
            'category_id'         => ['nullable', Rule::exists('categories', 'id')->where('tenant_id', $tenantId)],
            'category_name'       => 'nullable|string|max:255',
            'stock'               => 'nullable|integer|min:0',
            'low_stock_threshold' => 'nullable|integer|min:0',
            'shipping_type'       => 'nullable|in:free,governorate,paid,calculated',
            'image_url'           => 'nullable|string|max:1000',
            'sizes'               => 'nullable|array',
            'sizes.*'             => 'string|max:100',
            'colors'              => 'nullable|array',
            'colors.*'            => 'nullable',
            'custom_variants'     => 'nullable|array',
            'variants_stock'      => 'nullable|array',
            'price_tiers'         => 'nullable|array',
        ]);
    }

    protected function buildProductData(Request $request, array $validated, int $tenantId, bool $isUpdate): array
    {
        $data = [];

        if (!$isUpdate) {
            $data['tenant_id'] = $tenantId;
            $data['category_id'] = $this->resolveCategoryId(
                $tenantId,
                $validated['category_id'] ?? null,
                $validated['category_name'] ?? null
            );
        } elseif (array_key_exists('category_id', $validated) || array_key_exists('category_name', $validated)) {
            $data['category_id'] = $this->resolveCategoryId(
                $tenantId,
                $validated['category_id'] ?? null,
                $validated['category_name'] ?? null
            );
        }

        if (array_key_exists('name', $validated)) {
            $data['name'] = $validated['name'];
        }
        if (array_key_exists('description', $validated)) {
            $data['description'] = $validated['description'];
        }
        if (array_key_exists('image_url', $validated)) {
            $data['image_url'] = $validated['image_url'];
        }

        if (array_key_exists('price_after', $validated) || array_key_exists('price', $validated)) {
            $sellingPrice = (int) round((float) ($validated['price_after'] ?? $validated['price']));
            $data['price'] = $sellingPrice;
            $data['price_after'] = $sellingPrice;
        }
        if (array_key_exists('price_before', $validated)) {
            $data['price_before'] = (int) round((float) ($validated['price_before'] ?? 0));
        } elseif (!$isUpdate) {
            $data['price_before'] = 0;
        }

        if (array_key_exists('stock', $validated)) {
            $data['stock'] = (int) $validated['stock'];
        } elseif (!$isUpdate) {
            $data['stock'] = 100;
        }

        if (array_key_exists('low_stock_threshold', $validated)) {
            $data['low_stock_threshold'] = (int) ($validated['low_stock_threshold'] ?? 5);
        } elseif (!$isUpdate) {
            $data['low_stock_threshold'] = 5;
        }

        if (array_key_exists('shipping_type', $validated)) {
            $shippingType = $validated['shipping_type'] ?? 'free';
            $data['shipping_type'] = in_array($shippingType, ['paid', 'calculated'], true)
                ? 'governorate'
                : $shippingType;
        } elseif (!$isUpdate) {
            $data['shipping_type'] = 'free';
        }

        if ($request->has('sizes')) {
            $sizes = array_values(array_unique(array_filter(array_map('trim', (array) $request->input('sizes', [])))));
            $data['sizes'] = count($sizes) > 0 ? $sizes : null;
        }

        if ($request->has('colors')) {
            $rawColors = (array) $request->input('colors', []);
            $hasAnyColorImg = false;
            $normalizedColors = [];
            $seenNames = [];
            foreach ($rawColors as $c) {
                if (is_string($c) || is_numeric($c)) {
                    $name = trim((string) $c);
                    if ($name !== '' && !isset($seenNames[$name])) {
                        $seenNames[$name] = true;
                        $normalizedColors[] = ['name' => $name, 'image' => null];
                    }
                } elseif (is_array($c) && !empty($c['name'])) {
                    $name = trim((string) $c['name']);
                    $img = !empty($c['image']) ? trim((string) $c['image']) : (!empty($c['image_path']) ? trim((string) $c['image_path']) : null);
                    if ($img) {
                        $hasAnyColorImg = true;
                    }
                    if ($name !== '' && !isset($seenNames[$name])) {
                        $seenNames[$name] = true;
                        $normalizedColors[] = ['name' => $name, 'image' => $img];
                    }
                }
            }
            $data['colors'] = count($normalizedColors) > 0
                ? ($hasAnyColorImg ? $normalizedColors : array_map(fn($item) => $item['name'], $normalizedColors))
                : null;
        }

        if ($request->has('custom_variants')) {
            $data['custom_variants'] = $this->normalizeCustomVariants($request->input('custom_variants'));
        }

        if ($request->has('variants_stock')) {
            $data['variants_stock'] = $this->normalizeVariantsStock($request->input('variants_stock'));
        }

        if ($request->has('price_tiers')) {
            $tiers = collect((array) $request->input('price_tiers', []))
                ->filter(fn($t) => is_array($t) && isset($t['min_qty'], $t['price']) && (int) $t['min_qty'] >= 2 && (float) $t['price'] > 0)
                ->map(fn($t) => [
                    'min_qty' => (int) $t['min_qty'],
                    'price'   => (int) round((float) $t['price']),
                ])
                ->values()
                ->all();
            $data['price_tiers'] = count($tiers) > 0 ? $tiers : null;
        }

        return $data;
    }

    protected function resolveCategoryId(int $tenantId, $categoryId = null, ?string $categoryName = null): int
    {
        if (!empty($categoryId)) {
            return (int) $categoryId;
        }

        if (!empty($categoryName)) {
            $trimmed = trim($categoryName);
            $cat = Category::where('tenant_id', $tenantId)
                ->where(function ($q) use ($trimmed) {
                    $q->where('name', $trimmed)
                      ->orWhere('name_ar', $trimmed)
                      ->orWhere('name_en', $trimmed);
                })
                ->first();

            if (!$cat) {
                $cat = Category::create([
                    'tenant_id' => $tenantId,
                    'name'      => $trimmed,
                    'name_ar'   => $trimmed,
                    'name_en'   => $trimmed,
                ]);
            }

            return $cat->id;
        }

        $firstCategoryId = Category::where('tenant_id', $tenantId)->value('id');
        if ($firstCategoryId) {
            return (int) $firstCategoryId;
        }

        $defaultCategory = Category::create([
            'tenant_id' => $tenantId,
            'name'      => 'عام',
            'name_ar'   => 'عام',
            'name_en'   => 'General',
        ]);

        return $defaultCategory->id;
    }

    /**
     * توحيد صيغة المتغيرات المخصصة سواء أُرسلت كمصفوفة [{name, values}] أو كـ key => values
     */
    protected function normalizeCustomVariants($input): ?array
    {
        if (is_string($input)) {
            $input = json_decode($input, true);
        }
        if (!is_array($input) || empty($input)) {
            return null;
        }

        $normalized = [];

        $extractCleanVals = function (array $vals): array {
            $clean = [];
            $seen = [];
            $hasImg = false;
            foreach ($vals as $v) {
                if (is_string($v) || is_numeric($v)) {
                    $name = trim((string) $v);
                    if ($name !== '' && !isset($seen[$name])) {
                        $seen[$name] = true;
                        $clean[] = ['name' => $name, 'image' => null];
                    }
                } elseif (is_array($v) && !empty($v['name'])) {
                    $name = trim((string) $v['name']);
                    $img = !empty($v['image']) ? trim((string) $v['image']) : (!empty($v['image_path']) ? trim((string) $v['image_path']) : null);
                    if ($img) {
                        $hasImg = true;
                    }
                    if ($name !== '' && !isset($seen[$name])) {
                        $seen[$name] = true;
                        $clean[] = ['name' => $name, 'image' => $img];
                    }
                }
            }
            return $hasImg ? $clean : array_map(fn($x) => $x['name'], $clean);
        };

        if (!array_is_list($input)) {
            foreach ($input as $name => $values) {
                $cleanName = trim((string) $name);
                $cleanValues = $extractCleanVals(is_array($values) ? $values : [$values]);

                if ($cleanName !== '' && count($cleanValues) > 0) {
                    $normalized[] = [
                        'name'   => $cleanName,
                        'values' => $cleanValues,
                    ];
                }
            }
        } else {
            foreach ($input as $item) {
                if (!is_array($item)) {
                    continue;
                }
                $cleanName = trim((string) ($item['name'] ?? ''));
                $rawVals = $item['values'] ?? ($item['options'] ?? []);
                $cleanValues = $extractCleanVals(is_array($rawVals) ? $rawVals : [$rawVals]);

                if ($cleanName !== '' && count($cleanValues) > 0) {
                    $normalized[] = [
                        'name'   => $cleanName,
                        'values' => $cleanValues,
                    ];
                }
            }
        }

        return count($normalized) > 0 ? $normalized : null;
    }

    /**
     * توحيد صيغة مخزون المتغيرات شاملة المقاس واللون وأي متغيرات مخصصة (options)
     */
    protected function normalizeVariantsStock($input): ?array
    {
        if (is_string($input)) {
            $input = json_decode($input, true);
        }
        if (!is_array($input) || empty($input)) {
            return null;
        }

        $rows = [];
        foreach ($input as $row) {
            if (!is_array($row)) {
                continue;
            }

            $size = isset($row['size']) && trim((string) $row['size']) !== '' ? trim((string) $row['size']) : null;
            $color = isset($row['color']) && trim((string) $row['color']) !== '' ? trim((string) $row['color']) : null;

            $rawOptions = $row['options'] ?? ($row['custom_variants'] ?? []);
            $options = [];
            if (is_array($rawOptions)) {
                foreach ($rawOptions as $k => $v) {
                    if (is_array($v) && isset($v['name'], $v['value'])) {
                        $optName = trim((string) $v['name']);
                        $optVal = trim((string) $v['value']);
                        if ($optName !== '' && $optVal !== '') {
                            $options[$optName] = $optVal;
                        }
                    } elseif (is_string($k) && trim($k) !== '' && trim((string) $v) !== '') {
                        $options[trim($k)] = trim((string) $v);
                    }
                }
            }

            $price = (isset($row['price']) && $row['price'] !== '' && is_numeric($row['price']) && (float) $row['price'] > 0)
                ? (int) round((float) $row['price'])
                : '';

            $qty = (isset($row['qty']) && $row['qty'] !== '' && $row['qty'] !== null)
                ? max(0, (int) $row['qty'])
                : 100;

            $rows[] = [
                'size'    => $size,
                'color'   => $color,
                'options' => $options,
                'price'   => $price,
                'qty'     => $qty,
            ];
        }

        return count($rows) > 0 ? $rows : null;
    }
}
