<?php

namespace App\Http\Controllers\Merchant;

use App\Http\Controllers\Controller;
use App\Models\Setting;
use App\Models\ShippingGovernorate;
use App\Models\Tenant;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class ShippingController extends Controller
{
    public function index()
    {
        $governorates = ShippingGovernorate::orderBy('name')->get();
        $tenantId = app()->bound(Tenant::class)
            ? app(Tenant::class)?->id
            : (session()->get('tenant_id') ?? config('tenant.id'));

        return Inertia::render('Merchant/Shipping/Index', [
            'governorates' => $governorates,
            'freeShipping' => [
                'enabled'   => (string) Setting::get('free_shipping_enabled', '0', $tenantId) === '1',
                'threshold' => (int) round((float) Setting::get('free_shipping_threshold', 0, $tenantId)),
            ],
        ]);
    }

    public function updateFreeShippingSettings(Request $request)
    {
        $validated = $request->validate([
            'enabled'   => ['required', 'boolean'],
            'threshold' => ['nullable', 'integer', 'min:0', 'max:1000000'],
        ], [
            'threshold.integer' => 'الحد الأدنى يجب أن يكون رقماً صحيحاً',
            'threshold.min'     => 'الحد الأدنى لا يمكن أن يكون أقل من صفر',
            'threshold.max'     => 'الحد الأدنى مرتفع جداً',
        ]);

        $enabled = (bool) $validated['enabled'];
        $threshold = (int) ($validated['threshold'] ?? 0);

        if ($enabled && $threshold < 1) {
            throw ValidationException::withMessages([
                'threshold' => 'يرجى إدخال مبلغ صحيح أكبر من صفر لتفعيل الشحن المجاني التلقائي',
            ]);
        }

        $tenantId = app()->bound(Tenant::class)
            ? app(Tenant::class)?->id
            : (session()->get('tenant_id') ?? config('tenant.id'));

        Setting::set('free_shipping_enabled', $enabled ? '1' : '0', 'shipping', $tenantId);
        Setting::set('free_shipping_threshold', (string) max(0, $threshold), 'shipping', $tenantId);

        return redirect()->route('shipping.index')
            ->with('success', 'تم حفظ إعدادات الشحن المجاني التلقائي بنجاح ✓');
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'name'      => ['required', 'string', 'max:255'],
            'price'     => ['required', 'integer', 'min:0'],
            'is_active' => ['boolean'],
        ], [
            'name.required'  => 'اسم المحافظة مطلوب',
            'price.required' => 'سعر الشحن مطلوب',
            'price.integer'  => 'سعر الشحن يجب أن يكون رقمًا صحيحًا',
            'price.min'      => 'سعر الشحن لا يمكن أن يكون أقل من صفر',
        ]);

        $validated['is_active'] = $request->boolean('is_active', true);

        ShippingGovernorate::create($validated);

        return redirect()->route('shipping.index')
            ->with('success', 'تمت إضافة المحافظة بنجاح');
    }

    public function update(Request $request, ShippingGovernorate $governorate)
    {
        $validated = $request->validate([
            'name'      => ['required', 'string', 'max:255'],
            'price'     => ['required', 'integer', 'min:0'],
            'is_active' => ['boolean'],
        ], [
            'name.required'  => 'اسم المحافظة مطلوب',
            'name.max'       => 'اسم المحافظة يجب ألا يزيد عن 255 حرفًا',
            'price.required' => 'سعر الشحن مطلوب',
            'price.integer'  => 'سعر الشحن يجب أن يكون رقمًا صحيحًا',
            'price.min'      => 'سعر الشحن لا يمكن أن يكون أقل من صفر',
        ]);

        $validated['is_active'] = $request->boolean('is_active', false);

        $governorate->update($validated);

        return redirect()->route('shipping.index')
            ->with('success', 'تم تحديث بيانات المحافظة بنجاح');
    }

    public function toggleStatus(ShippingGovernorate $governorate)
    {
        $governorate->update([
            'is_active' => !$governorate->is_active
        ]);

        return redirect()->route('shipping.index')
            ->with('success', $governorate->is_active ? 'تم تفعيل المحافظة' : 'تم إلغاء تفعيل المحافظة');
    }

    public function destroy(ShippingGovernorate $governorate)
    {
        $governorate->delete();

        return redirect()->route('shipping.index')
            ->with('success', 'تم حذف المحافظة بنجاح');
    }
}

