<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // الثقة في البروكسي العكسي لترويسات SSL
        $middleware->trustProxies(at: '*');

        // Global middleware - يُطبَّق على جميع الطلبات
        $middleware->append(\App\Http\Middleware\SecurityHeaders::class);

        // إضافة SanitizeInputs و SetLocale لمجموعة web
        $middleware->web(append: [
            \App\Http\Middleware\HandleImpersonation::class,
            \App\Http\Middleware\HandleInertiaRequests::class,
            \App\Http\Middleware\SanitizeInputs::class,
            \App\Http\Middleware\SetLocale::class,
            \App\Http\Middleware\DetectStoreCurrency::class,
            \App\Http\Middleware\AppendMenusToSettingsResponse::class,
        ]);

        // إضافة SanitizeInputs لمجموعة api
        $middleware->api(append: [
            \App\Http\Middleware\SanitizeInputs::class,
        ]);

        $middleware->alias([
            'tenant'           => \App\Http\Middleware\TenantMiddleware::class,
            'tenant.identify'  => \App\Http\Middleware\IdentifyTenant::class,
            'tenant.active'    => \App\Http\Middleware\EnsureTenantIsActive::class,
            'permission'       => \App\Http\Middleware\CheckPermission::class,
            'super_admin'      => \App\Http\Middleware\SuperAdminMiddleware::class,
            'auth.apikey'      => \App\Http\Middleware\AuthenticateApiKey::class,
            'security.headers' => \App\Http\Middleware\SecurityHeaders::class,
            'impersonate.cookie' => \App\Http\Middleware\HandleImpersonation::class,
            'store.currency'   => \App\Http\Middleware\DetectStoreCurrency::class,
        ]);

        // ضمان تشغيل تحديد المتجر قبل تحديد العملة بعد بدء الجلسة
        $middleware->appendToPriorityList(
            \Illuminate\Session\Middleware\StartSession::class,
            \App\Http\Middleware\IdentifyTenant::class
        );
        $middleware->appendToPriorityList(
            \App\Http\Middleware\IdentifyTenant::class,
            \App\Http\Middleware\TenantMiddleware::class
        );
        $middleware->appendToPriorityList(
            \App\Http\Middleware\TenantMiddleware::class,
            \App\Http\Middleware\DetectStoreCurrency::class
        );

        // استثناء مسارات الطلبات وإتمام الشراء العامة من CSRF لضمان عملها بسلاسة داخل متصفحات الموبايل والتطبيقات (FB/Instagram In-App Browser)
        $middleware->validateCsrfTokens(except: [
            '*/admin/logout',
            'logout',
            'tenants/*',
            'tenants',
            'subscriptions/*',
            'backups/*',
            'backups',
            // Public Storefront & In-App Browser Checkout Routes
            'orders',
            'orders/*',
            'checkout',
            'checkout/*',
            'api/orders',
            'api/orders/*',
            'api/cart/*',
            'api/reviews/*',
            'api/search/*',
            'api/wishlist/*',
            'api/tracking',
            'shop/store-rating',
            'shop/checkout/track-partial',
            'lp/*/convert',
            'public-api/*',
            'api/webhooks/*',
            // Payment Gateway Callbacks
            '*/admin/wallet/kashier-callback',
            '*/admin/wallet/paymob-callback',
            '*/wallet/kashier-callback',
            '*/wallet/paymob-callback',
            'admin/wallet/kashier-callback',
            'admin/wallet/paymob-callback',
            'wallet/kashier-callback',
            'wallet/paymob-callback',
        ]);

        $middleware->redirectTo(
            guests: function (\Illuminate\Http\Request $request) {
                if (str_starts_with($request->getHost(), 'app.')) {
                    return '/login'; // Super Admin login
                }
                return '/admin/login'; // Merchant login
            },
            users: function (\Illuminate\Http\Request $request) {
                $user = $request->user();
                if ($user) {
                    $host     = $request->getHost();
                    $scheme   = $request->getScheme();
                    $port     = $request->getPort();
                    $portStr  = ($port && $port != 80 && $port != 443) ? ':' . $port : '';

                    if ($user->isSuperAdmin()) {
                        if (str_starts_with($host, 'app.')) {
                            return '/dashboard';
                        }
                        $parts = explode('.', $host);
                        $baseHost = count($parts) >= 3 ? implode('.', array_slice($parts, 1)) : $host;
                        return "{$scheme}://app.{$baseHost}{$portStr}/dashboard";
                    }

                    if ($user->isMerchant() || $user->isStaff()) {
                        $tenant = $user->currentTenant
                            ?? $user->ownedTenants()->first()
                            ?? $user->tenants()->first();
                        if ($tenant) {
                            $parts = explode('.', $host);
                            $baseHost = count($parts) >= 3 ? implode('.', array_slice($parts, 1)) : $host;
                            if ($host === "{$tenant->slug}.{$baseHost}") {
                                return '/admin/dashboard';
                            }
                            return "{$scheme}://{$tenant->slug}.{$baseHost}{$portStr}/admin/dashboard";
                        }
                    }

                    if ($user->isCustomer()) {
                        $tenant = $user->currentTenant;
                        if ($tenant) {
                            $parts = explode('.', $host);
                            $baseHost = count($parts) >= 3 ? implode('.', array_slice($parts, 1)) : $host;
                            if ($host === "{$tenant->slug}.{$baseHost}") {
                                return '/account';
                            }
                            return "{$scheme}://{$tenant->slug}.{$baseHost}{$portStr}/account";
                        }
                    }
                }

                // fallback
                if (str_starts_with($request->getHost(), 'app.')) {
                    return '/dashboard';
                }
                return '/admin/dashboard';
            }
        );
    })
    ->withSchedule(function ($schedule) {
        // فحص الاشتراكات المنتهية يومياً
        $schedule->command('subscriptions:check-expired')->daily();
        // تنظيف الملفات المؤقتة أسبوعياً
        $schedule->command('storage:cleanup-temp')->weekly();
        // تحديث إحصائيات الداشبورد كل ساعة
        $schedule->command('stats:update-dashboard')->hourly();
        // فحص صحة النظام كل 10 دقائق
        $schedule->command('monitor:health')->everyTenMinutes();
        // مزامنة حالات الشحنات من شركات الشحن (مثل J&T) كل 10 دقائق
        $schedule->command('shipments:sync-status')->everyTenMinutes()->withoutOverlapping();
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->report(function (\Throwable $e) {
            \Illuminate\Support\Facades\Log::channel('ordersaif-errors')->error($e->getMessage(), [
                'exception' => get_class($e),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
                'trace' => collect($e->getTrace())->take(10)->toArray(),
                'url' => request()?->fullUrl(),
                'method' => request()?->method(),
                'input' => request()?->except(['password', 'password_confirmation']),
            ]);
        });

        // معالجة ذكية لخطأ 419 وتجديد الجلسة بدون إظهار صفحة بيضاء
        $exceptions->respond(function (\Symfony\Component\HttpFoundation\Response $response, \Throwable $e, \Illuminate\Http\Request $request) {
            if ($response->getStatusCode() === 419) {
                return back()->with([
                    'error' => 'انتهت صلاحية الصفحة وتم تجديد الجلسة، برجاء المحاولة مرة أخرى.',
                ]);
            }
            return $response;
        });
    })
    ->withSchedule(function (\Illuminate\Console\Scheduling\Schedule $schedule): void {
        // نسخ احتياطي يومي لقاعدة البيانات الساعة 2:00 صباحاً
        $schedule->command('backup:database')->daily()->at('02:00');
    })
    ->create();
