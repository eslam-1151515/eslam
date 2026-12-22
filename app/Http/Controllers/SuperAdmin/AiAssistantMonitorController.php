<?php

namespace App\Http\Controllers\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Models\AiActionLog;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\Tenant;
use App\Services\SettingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class AiAssistantMonitorController extends Controller
{
    public function index(Request $request, SettingService $settingService): Response
    {
        $helpfulCount = AiMessage::where('rating', 'helpful')->count();
        $notHelpfulCount = AiMessage::where('rating', 'not_helpful')->count();
        $totalRated = $helpfulCount + $notHelpfulCount;

        $stats = [
            'total_conversations' => AiConversation::count(),
            'messages_today'      => AiMessage::whereDate('created_at', today())->count(),
            'executed_actions'    => AiActionLog::where('status', 'executed')->count(),
            'helpful_count'       => $helpfulCount,
            'not_helpful_count'   => $notHelpfulCount,
            'satisfaction_rate'   => $totalRated > 0 ? round(($helpfulCount / $totalRated) * 100, 1) : 0,
        ];

        $tenantId = $request->filled('tenant_id') ? $request->integer('tenant_id') : null;
        $storeSearch = trim((string) $request->input('store_search', ''));
        $search = trim((string) $request->input('search', ''));
        $rating = $request->input('rating');
        $hasActions = $request->boolean('has_actions');
        $dateFrom = $request->input('date_from');
        $dateTo = $request->input('date_to');

        $selectedTenant = null;
        $conversations = null;
        $stores = null;

        if ($tenantId) {
            $selectedTenant = Tenant::select('id', 'name', 'slug')->findOrFail($tenantId);

            $convQuery = AiConversation::query()
                ->where('tenant_id', $selectedTenant->id)
                ->with(['user:id,name,email'])
                ->withCount('actionLogs');

            if ($search !== '') {
                $convQuery->where(function ($q) use ($search) {
                    $q->where('title', 'like', "%{$search}%")
                        ->orWhereHas('user', function ($uq) use ($search) {
                            $uq->where('name', 'like', "%{$search}%")
                                ->orWhere('email', 'like', "%{$search}%");
                        })
                        ->orWhereHas('messages', function ($mq) use ($search) {
                            $mq->where('content', 'like', "%{$search}%");
                        });
                });
            }

            if (in_array($rating, ['helpful', 'not_helpful'], true)) {
                $convQuery->whereHas('messages', fn ($mq) => $mq->where('rating', $rating));
            }

            if ($hasActions) {
                $convQuery->whereHas('actionLogs');
            }

            if ($dateFrom) {
                $convQuery->whereDate('created_at', '>=', $dateFrom);
            }

            if ($dateTo) {
                $convQuery->whereDate('created_at', '<=', $dateTo);
            }

            $conversations = $convQuery
                ->orderByDesc('last_message_at')
                ->orderByDesc('id')
                ->paginate(10)
                ->withQueryString();
        } else {
            $convScope = function ($cq) use ($search, $rating, $hasActions, $dateFrom, $dateTo) {
                if ($search !== '') {
                    $cq->where(function ($q) use ($search) {
                        $q->where('title', 'like', "%{$search}%")
                            ->orWhereHas('messages', fn ($mq) => $mq->where('content', 'like', "%{$search}%"));
                    });
                }
                if (in_array($rating, ['helpful', 'not_helpful'], true)) {
                    $cq->whereHas('messages', fn ($mq) => $mq->where('rating', $rating));
                }
                if ($hasActions) {
                    $cq->whereHas('actionLogs');
                }
                if ($dateFrom) {
                    $cq->whereDate('created_at', '>=', $dateFrom);
                }
                if ($dateTo) {
                    $cq->whereDate('created_at', '<=', $dateTo);
                }
            };

            $storesQuery = Tenant::query()
                ->select('tenants.id', 'tenants.name', 'tenants.slug')
                ->whereHas('aiConversations', $convScope)
                ->withCount(['aiConversations as conversations_count' => $convScope])
                ->withSum(['aiConversations as total_messages' => $convScope], 'message_count')
                ->withCount('aiActionLogs as actions_count')
                ->addSelect([
                    'last_activity_at' => AiConversation::selectRaw('MAX(COALESCE(last_message_at, updated_at))')
                        ->whereColumn('ai_conversations.tenant_id', 'tenants.id'),
                ]);

            if ($storeSearch !== '') {
                $storesQuery->where(function ($q) use ($storeSearch) {
                    $q->where('tenants.name', 'like', "%{$storeSearch}%")
                        ->orWhere('tenants.slug', 'like', "%{$storeSearch}%");
                });
            }

            $stores = $storesQuery
                ->orderByDesc('last_activity_at')
                ->orderByDesc('tenants.id')
                ->paginate(10)
                ->withQueryString();
        }

        return Inertia::render('SuperAdmin/AiAssistant/Index', [
            'stats'          => $stats,
            'stores'         => $stores,
            'selectedTenant' => $selectedTenant,
            'conversations'  => $conversations,
            'filters'        => $request->only(['tenant_id', 'store_search', 'search', 'rating', 'has_actions', 'date_from', 'date_to']),
            'settings'       => [
                'max_messages_per_conversation' => (int) $settingService->getGlobal('ai_max_messages_per_conversation', 100),
                'daily_message_limit'           => (int) $settingService->getGlobal('ai_daily_message_limit', 100),
            ],
        ]);
    }

    public function show(AiConversation $conversation): JsonResponse
    {
        $conversation->load([
            'tenant:id,name,slug',
            'user:id,name,email',
            'messages'   => fn ($q) => $q->orderBy('id', 'asc'),
            'actionLogs' => fn ($q) => $q->orderBy('id', 'asc'),
        ]);

        return response()->json($conversation);
    }

    public function updateSettings(Request $request, SettingService $settingService): RedirectResponse
    {
        $validated = $request->validate([
            'max_messages_per_conversation' => 'required|integer|min:5|max:100',
            'daily_message_limit'           => 'required|integer|min:10|max:1000',
        ]);

        $settingService->setGlobal(
            'ai_max_messages_per_conversation',
            (string) $validated['max_messages_per_conversation'],
            'ai'
        );

        $settingService->setGlobal(
            'ai_daily_message_limit',
            (string) $validated['daily_message_limit'],
            'ai'
        );

        return redirect()->back()->with('success', 'تم تحديث إعدادات قول جزر بنجاح ✓');
    }
}
