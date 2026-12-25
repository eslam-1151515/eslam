<?php

namespace App\Http\Controllers\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Models\Setting;
use App\Models\StorefrontAiConversation;
use App\Models\StorefrontAiMessage;
use App\Services\Ai\VertexAiService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Inertia\Inertia;

class SalesChatMonitorController extends Controller
{
    public function index(Request $request)
    {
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

        $conversations = StorefrontAiConversation::with('tenant:id,name,slug,base_currency')
            ->where('message_count', '>', 0)
            ->orderByDesc('last_message_at')
            ->orderByDesc('id')
            ->limit(60)
            ->get()
            ->map(fn (StorefrontAiConversation $c) => [
                'id' => $c->id,
                'tenant_name' => $c->tenant?->name ?? '-',
                'tenant_slug' => $c->tenant?->slug ?? '-',
                'persona_name' => $c->persona_name,
                'dialect' => $c->dialect,
                'currency' => $c->currency,
                'customer_name' => $c->customer_name,
                'customer_phone' => $c->customer_phone,
                'order_reference' => $c->order_reference,
                'ip_address' => $c->ip_address,
                'message_count' => $c->message_count,
                'last_message_at' => optional($c->last_message_at)->format('Y-m-d H:i'),
                'created_at' => optional($c->created_at)->format('Y-m-d H:i'),
            ]);

        return Inertia::render('SuperAdmin/SalesChat/Index', [
            'settings' => $globalSettings,
            'stats' => $stats,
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
