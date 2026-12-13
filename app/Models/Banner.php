<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

use App\Traits\BelongsToTenant;
use Illuminate\Support\Facades\Storage;

class Banner extends Model
{
    use HasFactory, BelongsToTenant;

    protected $fillable = [
        'tenant_id',
        'title',
        'image_path',
        'link',
        'order',
        'is_active'
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'order' => 'integer'
    ];

    /**
     * هل المسار يخص صورة افتراضية مشتركة لا يجب حذفها من السيرفر؟
     */
    public static function isProtectedDefaultPath(?string $path): bool
    {
        if (empty($path)) {
            return false;
        }

        $normalized = ltrim(str_replace('\\', '/', $path), '/');

        return str_starts_with($normalized, 'banners/default_banner_')
            || str_starts_with($normalized, 'default_banners/')
            || str_starts_with($normalized, 'images/default_')
            || str_starts_with($normalized, 'demo/');
    }

    /**
     * حذف ملف الصورة من القرص فقط إذا لم يكن صورة افتراضية مشتركة
     */
    public static function deleteStoredFileIfNotProtected(?string $path): void
    {
        if (empty($path) || self::isProtectedDefaultPath($path)) {
            return;
        }

        if (Storage::disk('public')->exists($path)) {
            Storage::disk('public')->delete($path);
        }
    }

    /**
     * إرجاع رابط الصورة مع مسار احتياطي للبانرات الافتراضية المدمجة
     */
    public function resolveImageUrl(): ?string
    {
        $path = $this->image_path;
        if (empty($path)) {
            return null;
        }

        if (str_starts_with($path, 'http://') || str_starts_with($path, 'https://')) {
            return $path;
        }

        $normalized = ltrim(str_replace('\\', '/', $path), '/');
        if (str_starts_with($normalized, 'images/') || str_starts_with($normalized, 'seed-images/')) {
            return asset($normalized);
        }

        if (Storage::disk('public')->exists($normalized)) {
            return asset('storage/' . $normalized);
        }

        $baseName = basename($normalized);
        if (str_starts_with($baseName, 'default_banner_') && file_exists(public_path('images/default_banners/' . $baseName))) {
            return asset('images/default_banners/' . $baseName);
        }

        return asset('storage/' . $normalized);
    }

    /**
     * Scope للحصول على البانرات النشطة فقط
     */
    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }

    /**
     * Scope للحصول على البانرات مرتبة حسب الترتيب
     */
    public function scopeOrdered($query)
    {
        return $query->orderBy('order', 'asc');
    }
}
