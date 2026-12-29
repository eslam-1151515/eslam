<?php

namespace App\Http\Controllers\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Models\Setting;
use App\Models\StorefrontAiConversation;
use App\Models\StorefrontAiMessage;
use App\Models\Tenant;
use App\Services\Ai\VertexAiService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Inertia\Inertia;

class SalesChatMonitorController extends Controller
{
    public function index(Request $request)
    {
        $selectedTenantId = $request->integer('tenant_id') ?: null;
        $search = trim((string) $request->query('search', ''));

        $globalSettings = [
            'global_enabled' => (string) Setting::getGlobal('sales_chat_global_enabled', '1') !== '0',
            'limit_per_minute' => (int) Setting::getGlobal('sales_chat_limit_per_minute', 6),
            'limit_per_session' => (int) Setting::getGlobal('sales_chat_limit_per_session', 25),
            'limit_per_ip_daily' => (int) Setting::getGlobal('sales_chat_limit_per_ip_daily', 40),
            'limit_per_tenant_daily' => (int) Setting::getGlobal('sales_chat_limit_per_tenant_daily', 300),
        ];

        $stats = [
            'total_conversations' => StorefrontAiConversation::where('message_count', '>', 0)->count(),
            'total_messages' => StorefrontAiMessage::count(),
            'today_messages' => StorefrontAiMessage::where('created_at', '>=', now()->startOfDay())->count(),
            'orders_closed' => StorefrontAiConversation::whereNotNull('order_id')->count(),
            'tokens_today' => (int) StorefrontAiMessage::where('created_at', '>=', now()->startOfDay())
                ->selectRaw('COALESCE(SUM(COALESCE(tokens_in,0) + COALESCE(tokens_out,0)), 0) as total')
                ->value('total'),
        ];

        $tenantRows = StorefrontAiConversation::query()
            ->where('message_count', '>', 0)
            ->selectRaw('tenant_id, COUNT(*) as chats_count, SUM(message_count) as customer_messages_count, SUM(CASE WHEN order_id IS NOT NULL THEN 1 ELSE 0 END) as orders_closed, MAX(last_message_at) as last_message_at')
            ->groupBy('tenant_id')
            ->get();

        $msgCountsByTenant = StorefrontAiMessage::query()
            ->whereIn('conversation_id', StorefrontAiConversation::query()->where('message_count', '>', 0)->select('id'))
            ->selectRaw('tenant_id, COUNT(*) as total_messages')
            ->groupBy('tenant_id')
            ->pluck('total_messages', 'tenant_id');

        $tenants = Tenant::query()
            ->whereIn('id', $tenantRows->pluck('tenant_id')->filter()->unique()->all())
            ->get(['id', 'name', 'slug', 'base_currency'])
            ->keyBy('id');

        $storeBreakdown = $tenantRows
            ->map(function ($row) use ($tenants, $msgCountsByTenant) {
                $tenant = $tenants->get($row->tenant_id);
                $chatsCount = (int) $row->chats_count;
                $totalMessages = (int) ($msgCountsByTenant[$row->tenant_id] ?? 0);
                $customerMessages = (int) $row->customer_messages_count;
                $lastMsg = $row->last_message_at ? \Illuminate\Support\Carbon::parse($row->last_message_at)->format('Y-m-d H:i') : null;

                return [
                    'tenant_id' => (int) $row->tenant_id,
                    'tenant_name' => $tenant?->name ?? ('متجر #' . $row->tenant_id),
                    'tenant_slug' => $tenant?->slug ?? '-',
                    'base_currency' => $tenant?->base_currency ?? 'EGP',
                    'chats_count' => $chatsCount,
                    'total_messages' => $totalMessages,
                    'customer_messages' => $customerMessages,
                    'avg_messages_per_chat' => $chatsCount > 0 ? round($totalMessages / $chatsCount, 1) : 0,
                    'orders_closed' => (int) $row->orders_closed,
                    'last_message_at' => $lastMsg,
                ];
            })
            ->sortBy([
                ['chats_count', 'desc'],
                ['total_messages', 'desc'],
            ])
            ->values();

        $conversations = StorefrontAiConversation::with('tenant:id,name,slug,base_currency')
            ->withCount('messages')
            ->where('message_count', '>', 0)
            ->when($selectedTenantId, fn ($q) => $q->where('tenant_id', $selectedTenantId))
            ->when($search !== '', function ($q) use ($search) {
                $q->where(function ($sub) use ($search) {
                    $sub->where('customer_name', 'like', "%{$search}%")
                        ->orWhere('customer_phone', 'like', "%{$search}%")
                        ->orWhere('ip_address', 'like', "%{$search}%")
                        ->orWhere('order_reference', 'like', "%{$search}%");
                });
            })
            ->orderByDesc('last_message_at')
            ->orderByDesc('id')
            ->paginate(20)
            ->withQueryString()
            ->through(fn (StorefrontAiConversation $c) => [
                'id' => $c->id,
                'tenant_id' => $c->tenant_id,
                'tenant_name' => $c->tenant?->name ?? '-',
                'tenant_slug' => $c->tenant?->slug ?? '-',
                'persona_name' => $c->persona_name,
                'dialect' => $c->dialect,
                'currency' => $c->currency,
                'customer_name' => $c->customer_name,
                'customer_phone' => $c->customer_phone,
                'order_reference' => $c->order_reference,
                'ip_address' => $c->ip_address,
                'message_count' => (int) $c->message_count,
                'total_messages_count' => (int) ($c->messages_count ?? ($c->message_count * 2)),
                'last_message_at' => optional($c->last_message_at)->format('Y-m-d H:i'),
                'created_at' => optional($c->created_at)->format('Y-m-d H:i'),
            ]);

        return Inertia::render('SuperAdmin/SalesChat/Index', [
            'settings' => $globalSettings,
            'stats' => $stats,
            'storeBreakdown' => $storeBreakdown,
            'filters' => [
                'tenant_id' => $selectedTenantId,
                'search' => $search,
            ],
            'conversations' => $conversations,
            'aiHealth' => Cache::get(VertexAiService::FATAL_ERROR_CACHE_KEY),
        ]);
    }

    public function show(StorefrontAiConversation $conversation)
    {
        $conversation->load('tenant:id,name,slug');
        $messages = $conversation->messages()
            ->orderBy('id')
            ->get()
            ->map(fn (StorefrontAiMessage $m) => [
                'id' => $m->id,
                'role' => $m->role,
                'content' => $m->content,
                'rich_payload' => $m->rich_payload,
                'latency_ms' => $m->latency_ms,
                'tokens_in' => $m->tokens_in,
                'tokens_out' => $m->tokens_out,
                'created_at' => optional($m->created_at)->format('Y-m-d H:i'),
            ]);

        return response()->json([
            'conversation' => [
                'id' => $conversation->id,
                'tenant_name' => $conversation->tenant?->name ?? '-',
                'persona_name' => $conversation->persona_name,
                'dialect' => $conversation->dialect,
                'customer_name' => $conversation->customer_name,
                'customer_phone' => $conversation->customer_phone,
                'order_reference' => $conversation->order_reference,
                'ip_address' => $conversation->ip_address,
            ],
            'messages' => $messages,
        ]);
    }

    public function updateSettings(Request $request)
    {
        $validated = $request->validate([
            'global_enabled' => 'required|boolean',
            'limit_per_minute' => 'required|integer|min:2|max:30',
            'limit_per_session' => 'required|integer|min:5|max:100',
            'limit_per_ip_daily' => 'required|integer|min:10|max:200',
            'limit_per_tenant_daily' => 'required|integer|min:20|max:5000',
        ]);

        Setting::setGlobal('sales_chat_global_enabled', $validated['global_enabled'] ? '1' : '0', 'sales_chat');
        Setting::setGlobal('sales_chat_limit_per_minute', (string) $validated['limit_per_minute'], 'sales_chat');
        Setting::setGlobal('sales_chat_limit_per_session', (string) $validated['limit_per_session'], 'sales_chat');
        Setting::setGlobal('sales_chat_limit_per_ip_daily', (string) $validated['limit_per_ip_daily'], 'sales_chat');
        Setting::setGlobal('sales_chat_limit_per_tenant_daily', (string) $validated['limit_per_tenant_daily'], 'sales_chat');

        return back()->with('success', 'تم حفظ إعدادات وحدود مكافحة السبام بنجاح.');
    }
}
