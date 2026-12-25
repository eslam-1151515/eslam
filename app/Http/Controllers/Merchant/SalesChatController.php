<?php

namespace App\Http\Controllers\Merchant;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\Setting;
use App\Models\StorefrontAiConversation;
use App\Models\StorefrontAiMessage;
use App\Models\Tenant;
use App\Services\Ai\StorefrontSalesDialectResolver;
use Illuminate\Http\Request;
use Inertia\Inertia;

class SalesChatController extends Controller
{
    public function index(Request $request)
    {
        $tenant = $this->resolveTenant($request);
        abort_unless($tenant, 404);

        $dialectMeta = StorefrontSalesDialectResolver::resolve($tenant);
        $customNamesRaw = Setting::get('sales_chat_persona_names', '["سارة","سعاد","زينب"]', $tenant->id);
        $customNames = is_array($customNamesRaw) ? $customNamesRaw : (json_decode((string) $customNamesRaw, true) ?: []);
        if (count($customNames) < 3) {
            $customNames = ['سارة', 'سعاد', 'زينب'];
        }

        $settings = [
            'enabled' => (string) Setting::get('sales_chat_enabled', '1', $tenant->id) !== '0',
            'persona_names' => array_values(array_slice($customNames, 0, 3)),
            'welcome_message' => (string) Setting::get('sales_chat_welcome_message', '', $tenant->id),
            'accent_color' => (string) Setting::get('sales_chat_color', Setting::get('primary_color', '#e11d48', $tenant->id), $tenant->id),
            'allow_orders' => (string) Setting::get('sales_chat_allow_orders', '1', $tenant->id) !== '0',
            'custom_instructions' => (string) Setting::get('sales_chat_custom_instructions', '', $tenant->id),
        ];

        $totalConversations = StorefrontAiConversation::where('tenant_id', $tenant->id)->where('message_count', '>', 0)->count();
        $totalMessages = StorefrontAiMessage::where('tenant_id', $tenant->id)->count();
        $ordersQuery = StorefrontAiConversation::where('tenant_id', $tenant->id)->whereNotNull('order_id');
        $ordersCount = (clone $ordersQuery)->count();
        $orderIds = (clone $ordersQuery)->pluck('order_id')->filter()->all();
        $ordersRevenue = !empty($orderIds)
            ? (int) round((float) Order::withoutGlobalScopes()->where('tenant_id', $tenant->id)->whereIn('id', $orderIds)->sum('total'))
            : 0;

        $conversations = StorefrontAiConversation::where('tenant_id', $tenant->id)
            ->where('message_count', '>', 0)
            ->orderByDesc('last_message_at')
            ->orderByDesc('id')
            ->limit(40)
            ->get()
            ->map(fn (StorefrontAiConversation $c) => [
                'id' => $c->id,
                'persona_name' => $c->persona_name,
                'persona_avatar' => $c->persona_avatar ?: '/images/sales-avatars/sara.jpg',
                'dialect' => $c->dialect,
                'customer_name' => $c->customer_name,
                'customer_phone' => $c->customer_phone,
                'order_reference' => $c->order_reference,
                'message_count' => $c->message_count,
                'status' => $c->status,
                'last_message_at' => optional($c->last_message_at)->format('Y-m-d H:i'),
                'created_at' => optional($c->created_at)->format('Y-m-d H:i'),
            ]);

        return Inertia::render('Merchant/SalesChat/Index', [
            'settings' => $settings,
            'dialectMeta' => $dialectMeta,
            'stats' => [
                'total_conversations' => $totalConversations,
                'total_messages' => $totalMessages,
                'orders_count' => $ordersCount,
                'orders_revenue' => $ordersRevenue,
            ],
            'conversations' => $conversations,
        ]);
    }

    public function show(Request $request, StorefrontAiConversation $conversation)
    {
        $tenant = $this->resolveTenant($request);
        abort_unless($tenant && (int) $conversation->tenant_id === (int) $tenant->id, 404);

        $messages = $conversation->messages()
            ->orderBy('id')
            ->get()
            ->map(fn (StorefrontAiMessage $m) => [
                'id' => $m->id,
                'role' => $m->role,
                'content' => $m->content,
                'rich_payload' => $m->rich_payload,
                'created_at' => optional($m->created_at)->format('Y-m-d H:i'),
            ]);

        return response()->json([
            'conversation' => [
                'id' => $conversation->id,
                'persona_name' => $conversation->persona_name,
                'customer_name' => $conversation->customer_name,
                'customer_phone' => $conversation->customer_phone,
                'order_reference' => $conversation->order_reference,
                'dialect' => $conversation->dialect,
                'message_count' => $conversation->message_count,
            ],
            'messages' => $messages,
        ]);
    }

    public function updateSettings(Request $request)
    {
        $tenant = $this->resolveTenant($request);
        abort_unless($tenant, 404);

        $validated = $request->validate([
            'enabled' => 'required|boolean',
            'persona_names' => 'required|array|min:1|max:3',
            'persona_names.*' => 'nullable|string|max:30',
            'welcome_message' => 'nullable|string|max:300',
            'accent_color' => 'nullable|string|max:20',
            'allow_orders' => 'required|boolean',
            'custom_instructions' => 'nullable|string|max:1500',
        ]);

        $defaults = ['سارة', 'سعاد', 'زينب'];
        $names = [];
        for ($i = 0; $i < 3; $i++) {
            $n = trim((string) ($validated['persona_names'][$i] ?? ''));
            $names[] = $n !== '' ? $n : $defaults[$i];
        }

        Setting::set('sales_chat_enabled', $validated['enabled'] ? '1' : '0', 'sales_chat', $tenant->id);
        Setting::set('sales_chat_persona_names', json_encode($names, JSON_UNESCAPED_UNICODE), 'sales_chat', $tenant->id);
        Setting::set('sales_chat_welcome_message', trim((string) ($validated['welcome_message'] ?? '')), 'sales_chat', $tenant->id);
        Setting::set('sales_chat_color', trim((string) ($validated['accent_color'] ?? '#e11d48')) ?: '#e11d48', 'sales_chat', $tenant->id);
        Setting::set('sales_chat_allow_orders', $validated['allow_orders'] ? '1' : '0', 'sales_chat', $tenant->id);
        Setting::set('sales_chat_custom_instructions', trim((string) ($validated['custom_instructions'] ?? '')), 'sales_chat', $tenant->id);

        return back()->with('success', 'تم حفظ إعدادات البائعة الذكية بنجاح ✨');
    }

    private function resolveTenant(Request $request): ?Tenant
    {
        $tenant = $request->attributes->get('tenant')
            ?? (app()->bound(Tenant::class) ? app(Tenant::class) : null);

        if ($tenant instanceof Tenant) {
            return $tenant;
        }

        $tenantId = session()->get('tenant_id') ?? config('tenant.id');

        return $tenantId ? Tenant::find($tenantId) : null;
    }
}
