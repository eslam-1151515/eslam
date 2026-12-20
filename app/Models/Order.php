<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

use App\Traits\BelongsToTenant;

class Order extends Model
{
    use HasFactory, BelongsToTenant;
    
    protected $fillable = [
        'tenant_id',
        'user_id',
        'reference_number',
        'customer_name',
        'customer_email',
        'customer_phone',
        'customer_address',
        'ip_address',
        'ip_country',
        'governorate',
        'payment_method',
        'payment_status',
        'transaction_id',
        'payment_details',
        'fee_amount',
        'shipping_cost',
        'coupon_code',
        'discount',
        'items',
        'subtotal',
        'total',
        'currency',
        'exchange_rate',
        'base_currency',
        'base_total',
        'vat_amount',
        'vat_rate',
        'status',
        'is_unlocked',
        'unlocked_at',
        'is_printed',
        'printed_at',
        'notes',
        'whatsapp_status',
        'whatsapp_message_id',
        'whatsapp_sent_at',
        'whatsapp_response_at',
        'whatsapp_charge_amount',
        'whatsapp_replies',
    ];

    protected $casts = [
        'items' => 'array',
        'payment_details' => 'array',
        'fee_amount' => 'float',
        'shipping_cost' => 'float',
        'discount' => 'float',
        'subtotal' => 'float',
        'total' => 'float',
        'exchange_rate' => 'float',
        'base_total' => 'float',
        'vat_amount' => 'float',
        'vat_rate' => 'float',
        'is_unlocked' => 'boolean',
        'unlocked_at' => 'datetime',
        'is_printed' => 'boolean',
        'printed_at' => 'datetime',
        'whatsapp_sent_at' => 'datetime',
        'whatsapp_response_at' => 'datetime',
        'whatsapp_charge_amount' => 'float',
        'whatsapp_replies' => 'array',
        'created_at' => 'datetime:Y-m-d H:i:s',
        'updated_at' => 'datetime:Y-m-d H:i:s',
    ];

    /**
     * العلاقة مع الشحنة وشركة الشحن
     */
    public function shipment()
    {
        return $this->hasOne(\App\Models\Shipment::class);
    }

    /**
     * تحديد التوقيت للنموذج
     */
    protected $dateFormat = 'Y-m-d H:i:s';
    
    /**
     * Get the attributes that should be cast to dates.
     */
    protected function casts(): array
    {
        return [
            'items' => 'array',
            'payment_details' => 'array',
            'fee_amount' => 'float',
            'shipping_cost' => 'float',
            'discount' => 'float',
            'subtotal' => 'float',
            'total' => 'float',
            'exchange_rate' => 'float',
            'base_total' => 'float',
            'vat_amount' => 'float',
            'vat_rate' => 'float',
            'is_unlocked' => 'boolean',
            'unlocked_at' => 'datetime',
            'is_printed' => 'boolean',
            'printed_at' => 'datetime',
            'whatsapp_sent_at' => 'datetime',
            'whatsapp_response_at' => 'datetime',
            'whatsapp_charge_amount' => 'float',
            'whatsapp_replies' => 'array',
            'created_at' => 'datetime:Y-m-d H:i:s',
            'updated_at' => 'datetime:Y-m-d H:i:s',
        ];
    }

    /**
     * توليد رقم مرجعي عشوائي فريد مكون من 5 أرقام على مستوى المنصة بالكامل
     */
    public static function generateReferenceNumber()
    {
        for ($attempt = 0; $attempt < 50; $attempt++) {
            $referenceNumber = str_pad((string) random_int(10000, 99999), 5, '0', STR_PAD_LEFT);
            if (!self::withoutGlobalScopes()->where('reference_number', $referenceNumber)->exists()) {
                return $referenceNumber;
            }
        }

        // Fallback إلى 5 خانات hex في حال امتلاء نطاق الـ 5 أرقام
        do {
            $referenceNumber = strtoupper(substr(bin2hex(random_bytes(3)), 0, 5));
        } while (self::withoutGlobalScopes()->where('reference_number', $referenceNumber)->exists());

        return $referenceNumber;
    }

    /**
     * إنشاء طلب جديد مع رقم مرجعي وإعادة المحاولة عند تعارض التزامن
     */
    public static function createWithReference(array $data)
    {
        $maxAttempts = 5;

        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            $data['reference_number'] = self::generateReferenceNumber();

            try {
                return self::create($data);
            } catch (\Illuminate\Database\QueryException $e) {
                $isDuplicateRef = ($e->getCode() === '23000' || str_contains($e->getMessage(), '1062'))
                    && str_contains($e->getMessage(), 'reference_number');

                if (!$isDuplicateRef || $attempt === $maxAttempts) {
                    throw $e;
                }
            }
        }

        throw new \RuntimeException('Failed to generate a unique order reference number.');
    }

    protected static function booted()
    {
        static::creating(function ($order) {
            if (empty($order->ip_address) && request()) {
                $req = request();
                $order->ip_address = $req->header('CF-Connecting-IP')
                    ?: ($req->header('X-Forwarded-For') ? trim(explode(',', $req->header('X-Forwarded-For'))[0]) : null)
                    ?: $req->ip();
            }
            if (empty($order->ip_country) && request()) {
                $req = request();
                $order->ip_country = strtolower($req->header('CF-IPCountry') ?: $req->header('X-Country') ?: 'eg');
            }
        });

        static::created(function ($order) {
            if ($order->tenant_id) {
                try {
                    $tenant = \App\Models\Tenant::find($order->tenant_id);
                    if ($tenant) {
                        if ($tenant->isMonthlyPlan()) {
                            // Monthly Unlimited Plan: 100% UNLOCKED & FREE
                            static::where('id', $order->id)->update([
                                'is_unlocked' => true,
                                'unlocked_at' => now(),
                            ]);
                        } else {
                            // Free Trial Plan & Commission Plan: Deduct order unlock fee per new order if wallet balance is available
                            $unlockFee = ($tenant->wallet_currency === 'USD')
                                ? (float) \App\Models\Setting::getGlobal('order_fee_usd', 0.05)
                                : 2.0;

                            if (($tenant->wallet_balance ?? 0) >= $unlockFee) {
                                $tenant->decrement('wallet_balance', $unlockFee);
                                \App\Models\WalletTransaction::create([
                                    'tenant_id'   => $tenant->id,
                                    'amount'      => $unlockFee,
                                    'type'        => 'debit',
                                    'description' => 'رسوم فتح الطلب رقم (' . $order->reference_number . ')',
                                ]);
                                static::where('id', $order->id)->update([
                                    'is_unlocked' => true,
                                    'unlocked_at' => now(),
                                ]);
                            } else {
                                // Insufficient wallet balance -> Keep new order LOCKED until merchant tops up wallet
                                static::where('id', $order->id)->update([
                                    'is_unlocked' => false,
                                ]);
                            }
                        }
                    }
                } catch (\Exception $e) {
                    \Illuminate\Support\Facades\Log::warning('Order auto unlock fee failed: ' . $e->getMessage());
                }
            }
        });

        static::saved(function ($order) {
            if ($order->tenant_id) {
                \App\Services\CacheService::invalidateDashboardStats($order->tenant_id);
            }
            \Illuminate\Support\Facades\Cache::forget('admin_dashboard_stats');
        });

        static::deleting(function ($order) {
            \App\Models\Shipment::withoutGlobalScopes()->where('order_id', $order->id)->delete();
            \App\Models\OrderReturn::withoutGlobalScopes()->where('order_id', $order->id)->delete();
            \App\Models\StoreRating::withoutGlobalScopes()->where('order_id', $order->id)->update(['order_id' => null]);
            \App\Models\AbandonedCart::withoutGlobalScopes()->where('converted_order_id', $order->id)->update(['converted_order_id' => null]);
        });

        static::deleted(function ($order) {
            if ($order->tenant_id) {
                \App\Services\CacheService::invalidateDashboardStats($order->tenant_id);
            }
            \Illuminate\Support\Facades\Cache::forget('admin_dashboard_stats');
        });
    }

    /**
     * الحفاظ على التوقيت المحلي لمصر عند التسلسل لـ JSON
     */
    protected function serializeDate(\DateTimeInterface $date): string
    {
        return $date->format('Y-m-d H:i:s');
    }

    /**
     * حساب إجمالي عدد القطع في الطلب
     */
    public function getTotalItemsAttribute()
    {
        return collect($this->items)->sum('quantity');
    }

    public function isPaidOnline(): bool
    {
        return $this->payment_status === 'paid';
    }

    public function getCodDueAmount(): float
    {
        return $this->isPaidOnline() ? 0.0 : (float) ($this->total ?? 0);
    }

    public function getPaymentMethodLabel(): string
    {
        return match (strtolower((string) ($this->payment_method ?? 'cod'))) {
            'kashier' => 'كاشير (دفع إلكتروني)',
            'paymob'  => 'باي موب (دفع إلكتروني)',
            'fawry'   => 'فوري',
            'online'  => 'دفع إلكتروني',
            'cod', '' => 'الدفع عند الاستلام',
            default   => (string) $this->payment_method,
        };
    }

    public function getPaymentStatusLabel(): string
    {
        if ($this->isPaidOnline()) {
            return 'مدفوع إلكترونياً';
        }

        return match (strtolower((string) ($this->payment_status ?? ''))) {
            'failed' => 'فشل الدفع',
            'unpaid' => 'بانتظار الدفع',
            default  => 'تحصيل عند الاستلام',
        };
    }
}
