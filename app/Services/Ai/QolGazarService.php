<?php

namespace App\Services\Ai;

use App\Models\AiActionLog;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\Product;
use App\Models\Setting;
use App\Models\SupportContact;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

class QolGazarService
{
    private const MAX_TOOL_ROUNDS = 5;
    private const HISTORY_CONTEXT_LIMIT = 16;

    public function __construct(
        private readonly VertexAiService $vertexAi,
        private readonly QolGazarKnowledgeBase $knowledgeBase,
        private readonly QolGazarToolExecutor $toolExecutor
    ) {}

    /**
     * Get the merchant's current active conversation state.
     */
    public function getActiveState(Tenant $tenant, User $user): array
    {
        $conversation = AiConversation::query()
            ->where('tenant_id', $tenant->id)
            ->where('user_id', $user->id)
            ->where('status', 'active')
            ->latest('id')
            ->first();

        $messages = [];
        $pendingActions = [];

        if ($conversation) {
            $messages = $conversation->messages()
                ->with('actionLogs')
                ->orderByDesc('id')
                ->limit(50)
                ->get()
                ->reverse()
                ->map(fn (AiMessage $msg) => $this->formatMessage($msg))
                ->values()
                ->all();

            $pendingActions = $conversation->actionLogs()
                ->where('status', 'pending_confirmation')
                ->orderBy('id')
                ->get()
                ->map(fn (AiActionLog $log) => $this->formatActionLog($log))
                ->values()
                ->all();
        }

        return [
            'conversation' => $conversation ? $this->formatConversation($conversation) : null,
            'messages' => $messages,
            'pending_actions' => $pendingActions,
            'limits' => $this->getLimits($tenant, $conversation),
            'starter_questions' => $this->getStarterQuestions($tenant),
            'support_whatsapp_url' => $this->getSupportWhatsappUrl($tenant),
        ];
    }

    /**
     * Close any active conversation (preserving it for Super Admin) and return a fresh empty state.
     */
    public function startNewConversation(Tenant $tenant, User $user): array
    {
        AiConversation::query()
            ->where('tenant_id', $tenant->id)
            ->where('user_id', $user->id)
            ->where('status', 'active')
            ->update(['status' => 'closed']);

        return [
            'conversation' => null,
            'messages' => [],
            'pending_actions' => [],
            'limits' => $this->getLimits($tenant, null),
            'starter_questions' => $this->getStarterQuestions($tenant),
            'support_whatsapp_url' => $this->getSupportWhatsappUrl($tenant),
        ];
    }

    /**
     * Transcribe a merchant voice note via Vertex AI and process it as a normal Qol Gazar message.
     *
     * @param  array<int, array<string, mixed>>  $attachments
     */
    public function handleUserAudioMessage(
        Tenant $tenant,
        User $user,
        string $audioBytes,
        string $mimeType,
        ?int $conversationId = null,
        ?string $currentPath = null,
        array $attachments = []
    ): array {
        $transcription = $this->vertexAi->transcribeAudio($audioBytes, $mimeType);
        $transcript = trim((string) ($transcription['text'] ?? ''));

        if (empty($transcription['success']) || $transcript === '') {
            return [
                'transcription_failed' => true,
                'error' => 'مقدرتش أسمع الصوت بوضوح، ممكن تسجل الفويس تاني أو تكتب سؤالك؟',
            ];
        }

        return $this->handleUserMessage(
            tenant: $tenant,
            user: $user,
            message: '🎤 ' . $transcript,
            conversationId: $conversationId,
            currentPath: $currentPath,
            attachments: $attachments
        );
    }

    /**
     * Handle a merchant message, run Vertex AI + tool calling loop, and persist results.
     *
     * @param  array<int, array<string, mixed>>  $attachments
     */
    public function handleUserMessage(
        Tenant $tenant,
        User $user,
        string $message,
        ?int $conversationId = null,
        ?string $currentPath = null,
        array $attachments = []
    ): array {
        $cleanMessage = trim($message);
        if ($cleanMessage === '') {
            throw new RuntimeException('الرسالة فارغة.');
        }

        $conversation = $this->resolveOrCreateConversation($tenant, $user, $conversationId);
        $limits = $this->getLimits($tenant, $conversation);

        if ($limits['conversation_remaining'] <= 0) {
            return [
                'limit_reached' => true,
                'limit_type' => 'conversation',
                'error' => 'وصلت للحد الأقصى للرسائل في هذه المحادثة. يمكنك فتح محادثة جديدة للمتابعة.',
                'limits' => $limits,
                'conversation' => $this->formatConversation($conversation),
            ];
        }

        if ($limits['daily_remaining'] <= 0) {
            return [
                'limit_reached' => true,
                'limit_type' => 'daily',
                'error' => 'وصلت للحد اليومي للرسائل. يمكنك المحاولة غداً أو التواصل مع الدعم الفني عبر واتساب.',
                'limits' => $limits,
                'conversation' => $this->formatConversation($conversation),
            ];
        }

        // Save user message first
        $userMessage = AiMessage::create([
            'conversation_id' => $conversation->id,
            'tenant_id' => $tenant->id,
            'role' => 'user',
            'content' => $cleanMessage,
            'attachments' => !empty($attachments) ? $attachments : null,
        ]);

        if (empty($conversation->title)) {
            $conversation->title = Str::limit($cleanMessage, 80);
        }
        $conversation->message_count = ($conversation->message_count ?? 0) + 1;
        $conversation->last_message_at = now();
        $conversation->save();

        // Build Vertex AI conversation history
        $contents = $this->buildVertexContents($conversation);
        $systemInstruction = $this->knowledgeBase->buildSystemInstruction($tenant, $user, $currentPath);
        $toolDeclarations = $this->toolExecutor->getToolDeclarations();

        $totalTokensIn = 0;
        $totalTokensOut = 0;
        $totalLatencyMs = 0;
        $modelUsed = null;
        $executedToolCalls = [];
        $createdActionLogs = [];
        $finalText = '';
        $aiFailed = false;

        $retriedHallucination = false;
        for ($round = 0; $round < self::MAX_TOOL_ROUNDS; $round++) {
            $aiResult = $this->vertexAi->generateContent(
                systemInstruction: $systemInstruction,
                contents: $contents,
                functionDeclarations: $toolDeclarations
            );

            $totalLatencyMs += (int) ($aiResult['latency_ms'] ?? 0);
            $totalTokensIn += (int) ($aiResult['tokens_in'] ?? 0);
            $totalTokensOut += (int) ($aiResult['tokens_out'] ?? 0);
            $modelUsed = $aiResult['model_used'] ?? $modelUsed;

            if (!$aiResult['success']) {
                if (!empty($createdActionLogs)) {
                    $finalText = '';
                    break;
                }
                $aiFailed = true;
                $finalText = 'في ضغط لحظي على قول جزر دلوقتي؛ جرب تبعت رسالتك تاني بعد لحظات أو تواصل مع فريق خدمة العملاء من زرار الواتساب اللي تحت 💚';
                break;
            }

            $functionCalls = $aiResult['function_calls'] ?? [];
            if (empty($functionCalls)) {
                $candidateText = (string) ($aiResult['text'] ?? '');
                if (
                    !$retriedHallucination
                    && empty($createdActionLogs)
                    && empty($executedToolCalls)
                    && (
                        $this->looksLikeHallucinatedAction($candidateText)
                        || $this->looksLikeHallucinatedProductList($candidateText)
                        || $this->looksLikeStuckMissingFieldLoop($candidateText)
                        || $this->looksLikeFalseNoAccessClaim($candidateText)
                    )
                ) {
                    $retriedHallucination = true;
                    $contents[] = [
                        'role' => 'model',
                        'parts' => [['text' => $candidateText]],
                    ];
                    $contents[] = [
                        'role' => 'user',
                        'parts' => [[
                            'text' => 'تعليمات داخلية صامتة (ممنوع تماماً الاعتذار عنها أو الإشارة إليها أو ذكر كلمة "أداة" أو "استدعاء" للتاجر): نفّذ المطلوب الآن فوراً باستدعاء الوظيفة المناسبة (مثل search_products بدون query لعرض كل منتجات المتجر، أو update_product / create_product / create_landing_page مباشرة) دون اختراع بيانات ودون سؤال تأكيد كلامي مسبق.',
                        ]],
                    ];
                    continue;
                }

                $finalText = $candidateText;
                break;
            }

            // Append model tool call turn
            $contents[] = [
                'role' => 'model',
                'parts' => $aiResult['raw_parts'],
            ];

            // Execute each tool and build functionResponse parts
            $functionResponseParts = [];
            foreach ($functionCalls as $call) {
                $toolName = (string) ($call['name'] ?? '');
                $toolArgs = is_array($call['args'] ?? null) ? $call['args'] : [];

                $exec = $this->toolExecutor->executeTool(
                    tenant: $tenant,
                    user: $user,
                    conversationId: $conversation->id,
                    messageId: null,
                    toolName: $toolName,
                    args: $toolArgs
                );

                $toolSummary = $this->summarizeToolResultForContext($toolName, $exec['result'], $tenant);
                $executedToolCalls[] = [
                    'name' => $toolName,
                    'args' => $toolArgs,
                    'status' => $exec['action_log']?->status ?? 'read',
                    'context_note' => $toolSummary,
                ];

                if ($exec['action_log'] instanceof AiActionLog) {
                    $createdActionLogs[] = $exec['action_log'];
                }

                $functionResponseParts[] = [
                    'functionResponse' => [
                        'name' => $toolName,
                        'response' => [
                            'result' => $exec['result'],
                        ],
                    ],
                ];
            }

            $contents[] = [
                'role' => 'user',
                'parts' => $functionResponseParts,
            ];
        }

        if ($aiFailed && empty($createdActionLogs)) {
            $userMessage->delete();
            $remainingCount = AiMessage::query()
                ->where('conversation_id', $conversation->id)
                ->count();

            if ($remainingCount === 0) {
                $conversation->delete();
                $conversationForLimits = null;
            } else {
                $lastMsg = AiMessage::query()
                    ->where('conversation_id', $conversation->id)
                    ->latest('id')
                    ->first();
                $conversation->update([
                    'message_count' => $remainingCount,
                    'last_message_at' => $lastMsg?->created_at ?? $conversation->last_message_at,
                ]);
                $conversationForLimits = $conversation->fresh();
            }

            return [
                'ai_failed' => true,
                'error' => $finalText,
                'limits' => $this->getLimits($tenant, $conversationForLimits),
            ];
        }

        $hasPendingActions = collect($createdActionLogs)->contains(
            fn (AiActionLog $log) => $log->status === 'pending_confirmation'
        );

        if ($hasPendingActions) {
            if ($finalText === '' || $this->looksLikePrematureExecutionClaim($finalText)) {
                $finalText = 'جهّزتلك ملخص العملية في بطاقة التأكيد تحت؛ راجع التفاصيل واضغط على «تأكيد التنفيذ» لإتمامها أو «إلغاء».';
            }
        } elseif ($finalText === '' && !empty($executedToolCalls)) {
            $finalText = 'تم جلب البيانات المطلوبة بنجاح.';
        } elseif (empty($createdActionLogs) && $this->looksLikeHallucinatedAction($finalText)) {
            $finalText = 'عذراً، لم أتمكن من تنفيذ التعديل المطلوب حالياً لأن العملية لم تُسجَّل على النظام. ممكن توضحلي طلبك تاني أو تحدد التفاصيل المطلوبة عشان أجهّزلك بطاقة التأكيد؟';
        } elseif ($finalText === '') {
            $finalText = 'عذراً، لم يصلني رد واضح. ممكن تعيد صياغة طلبك؟';
        }

        [$cleanedContent, $navLinks] = $this->extractNavLinks($finalText);

        $assistantMessage = DB::transaction(function () use (
            $conversation,
            $tenant,
            $cleanedContent,
            $navLinks,
            $executedToolCalls,
            $totalLatencyMs,
            $totalTokensIn,
            $totalTokensOut,
            $modelUsed,
            $createdActionLogs
        ): AiMessage {
            $assistantMsg = AiMessage::create([
                'conversation_id' => $conversation->id,
                'tenant_id' => $tenant->id,
                'role' => 'assistant',
                'content' => $cleanedContent,
                'nav_links' => !empty($navLinks) ? $navLinks : null,
                'tool_calls' => !empty($executedToolCalls) ? $executedToolCalls : null,
                'latency_ms' => $totalLatencyMs ?: null,
                'tokens_in' => $totalTokensIn ?: null,
                'tokens_out' => $totalTokensOut ?: null,
                'model_used' => $modelUsed,
            ]);

            foreach ($createdActionLogs as $log) {
                $log->update(['message_id' => $assistantMsg->id]);
            }

            $conversation->increment('message_count');
            if (!empty($createdActionLogs)) {
                $conversation->increment('actions_count', count($createdActionLogs));
            }
            $conversation->update(['last_message_at' => now()]);

            return $assistantMsg;
        });

        $assistantMessage->load('actionLogs');
        $conversation->refresh();

        return [
            'limit_reached' => false,
            'conversation_id' => $conversation->id,
            'conversation' => $this->formatConversation($conversation),
            'user_message' => $this->formatMessage($userMessage),
            'assistant_message' => $this->formatMessage($assistantMessage),
            'action_logs' => collect($createdActionLogs)
                ->map(fn (AiActionLog $log) => $this->formatActionLog($log->fresh()))
                ->values()
                ->all(),
            'limits' => $this->getLimits($tenant, $conversation),
        ];
    }

    /**
     * Confirm and execute a pending sensitive action.
     */
    public function confirmAction(Tenant $tenant, User $user, AiActionLog $actionLog): array
    {
        if ((int) $actionLog->tenant_id !== (int) $tenant->id) {
            throw new RuntimeException('غير مصرح لك بتأكيد هذا الإجراء.');
        }

        $updatedLog = $this->toolExecutor->executeConfirmedAction($tenant, $actionLog);

        $followUp = null;
        if ($updatedLog->conversation_id) {
            $navLinks = $updatedLog->target_url ? [[
                'url' => $updatedLog->target_url,
                'label' => 'الانتقال للصفحة',
            ]] : null;

            $contentText = "✅ تم التأكيد والتنفيذ بنجاح: {$updatedLog->summary}";

            $followUp = AiMessage::create([
                'conversation_id' => $updatedLog->conversation_id,
                'tenant_id' => $tenant->id,
                'role' => 'assistant',
                'content' => $contentText,
                'nav_links' => $navLinks,
            ]);

            AiConversation::where('id', $updatedLog->conversation_id)->update([
                'message_count' => AiMessage::where('conversation_id', $updatedLog->conversation_id)->count(),
                'last_message_at' => now(),
            ]);
        }

        return [
            'success' => true,
            'action' => $this->formatActionLog($updatedLog),
            'assistant_message' => $followUp ? $this->formatMessage($followUp) : null,
        ];
    }

    /**
     * Cancel a pending sensitive action.
     */
    public function cancelAction(Tenant $tenant, User $user, AiActionLog $actionLog): array
    {
        if ((int) $actionLog->tenant_id !== (int) $tenant->id) {
            throw new RuntimeException('غير مصرح لك بإلغاء هذا الإجراء.');
        }

        if ($actionLog->status !== 'pending_confirmation') {
            throw new RuntimeException('لا يمكن إلغاء هذا الإجراء في حالته الحالية.');
        }

        $actionLog->update([
            'status' => 'cancelled',
        ]);
        $freshLog = $actionLog->fresh();

        $followUp = null;
        if ($freshLog->conversation_id) {
            $followUp = AiMessage::create([
                'conversation_id' => $freshLog->conversation_id,
                'tenant_id' => $tenant->id,
                'role' => 'assistant',
                'content' => "تم إلغاء التنفيذ: {$freshLog->summary}",
            ]);

            AiConversation::where('id', $freshLog->conversation_id)->update([
                'message_count' => AiMessage::where('conversation_id', $freshLog->conversation_id)->count(),
                'last_message_at' => now(),
            ]);
        }

        return [
            'success' => true,
            'action' => $this->formatActionLog($freshLog),
            'assistant_message' => $followUp ? $this->formatMessage($followUp) : null,
        ];
    }

    /**
     * Rate an assistant message as helpful or not_helpful (or null to clear).
     */
    public function rateMessage(Tenant $tenant, User $user, AiMessage $aiMessage, ?string $rating): AiMessage
    {
        if ((int) $aiMessage->tenant_id !== (int) $tenant->id || $aiMessage->role !== 'assistant') {
            throw new RuntimeException('غير مصرح لك بتقييم هذه الرسالة.');
        }

        if ($rating !== null && !in_array($rating, ['helpful', 'not_helpful'], true)) {
            throw new RuntimeException('قيمة التقييم غير صالحة.');
        }

        $aiMessage->update(['rating' => $rating]);

        return $aiMessage->fresh();
    }

    /**
     * Calculate conversation and daily usage limits from global settings.
     */
    public function getLimits(Tenant $tenant, ?AiConversation $conversation = null): array
    {
        $perConversationLimit = max(1, (int) Setting::getGlobal('ai_max_messages_per_conversation', 100));
        $dailyLimit = max(1, (int) Setting::getGlobal('ai_daily_message_limit', 100));

        $conversationUsed = $conversation
            ? AiMessage::query()
                ->where('conversation_id', $conversation->id)
                ->where('role', 'user')
                ->count()
            : 0;

        $dailyUsed = AiMessage::query()
            ->where('tenant_id', $tenant->id)
            ->where('role', 'user')
            ->whereDate('created_at', today())
            ->count();

        return [
            'per_conversation_limit' => $perConversationLimit,
            'conversation_used' => $conversationUsed,
            'conversation_remaining' => max(0, $perConversationLimit - $conversationUsed),
            'daily_limit' => $dailyLimit,
            'daily_used' => $dailyUsed,
            'daily_remaining' => max(0, $dailyLimit - $dailyUsed),
        ];
    }

    /**
     * Suggested starter questions shown in the Qol Gazar widget.
     *
     * @return array<int, array{text: string, nav_url: string, nav_label: string}>
     */
    public function getStarterQuestions(?Tenant $tenant = null): array
    {
        $regionWord = ($tenant && strtoupper((string) ($tenant->country_code ?? 'EG')) === 'SA')
            ? 'المناطق'
            : 'المحافظات';

        return [
            [
                'text'      => 'إيه ملخص طلبات ومبيعات متجري النهاردة؟',
                'nav_url'   => '/admin/orders',
                'nav_label' => 'الطلبات',
            ],
            [
                'text'      => 'إزاي أشحن المحفظة؟',
                'nav_url'   => '/admin/wallet',
                'nav_label' => 'شحن المحفظة',
            ],
            [
                'text'      => 'إيه هي الباقات والأسعار؟',
                'nav_url'   => '/admin/subscription',
                'nav_label' => 'الباقات والأسعار',
            ],
            [
                'text'      => 'إزاي أضيف منتج جديد في متجري؟',
                'nav_url'   => '/admin/products/create',
                'nav_label' => 'إضافة منتج',
            ],
            [
                'text'      => 'عايز أحسّن وصف منتج عندي في المتجر',
                'nav_url'   => '/admin/products',
                'nav_label' => 'المنتجات',
            ],
            [
                'text'      => 'إزاي أعدل أسعار الشحن لـ ' . $regionWord . '؟',
                'nav_url'   => '/admin/shipping',
                'nav_label' => 'أسعار الشحن',
            ],
            [
                'text'      => 'إزاي أعمل كوبون خصم لعملائي؟',
                'nav_url'   => '/admin/coupons',
                'nav_label' => 'الكوبونات',
            ],
            [
                'text'      => 'إزاي أربط شركة شحن أو الدفع الإلكتروني؟',
                'nav_url'   => '/admin/shipping-gateways',
                'nav_label' => 'شركات الشحن',
            ],
        ];
    }

    /**
     * Get active WhatsApp support URL for fallback escalation, appending the merchant's store link.
     */
    public function getSupportWhatsappUrl(?Tenant $tenant = null): ?string
    {
        $contact = SupportContact::query()
            ->where('type', 'whatsapp')
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->orderBy('id', 'desc')
            ->first();

        if ($contact) {
            $baseUrl = 'https://wa.me/' . $contact->clean_phone;
            $welcome = trim((string) ($contact->whatsapp_message ?? ''));
            if ($welcome === '') {
                $welcome = 'أهلاً فريق دعم أوردر سيف، محتاج مساعدة في متجري';
            }

            if ($tenant) {
                $storeUrl = $tenant->getStoreUrl();
                if ($storeUrl !== '' && !str_contains($welcome, $storeUrl)) {
                    $storeName = $tenant->store_name;
                    $welcome .= "\nالمتجر: {$storeName}\nرابط المتجر: {$storeUrl}";
                }
            }

            return $baseUrl . '?text=' . rawurlencode($welcome);
        }

        $fallbackUrl = Setting::getGlobal('support_whatsapp_url');
        if (!is_string($fallbackUrl) || $fallbackUrl === '') {
            return null;
        }

        if ($tenant && str_contains($fallbackUrl, 'wa.me/')) {
            $storeUrl = $tenant->getStoreUrl();
            if ($storeUrl !== '' && !str_contains($fallbackUrl, urlencode($storeUrl)) && !str_contains($fallbackUrl, $storeUrl)) {
                $sep = str_contains($fallbackUrl, '?') ? '&' : '?';
                return $fallbackUrl . $sep . 'text=' . rawurlencode("رابط المتجر: {$storeUrl}");
            }
        }

        return $fallbackUrl;
    }

    // =========================================================================
    // Helpers
    // =========================================================================

    private function resolveOrCreateConversation(Tenant $tenant, User $user, ?int $conversationId): AiConversation
    {
        if ($conversationId) {
            $existing = AiConversation::query()
                ->where('id', $conversationId)
                ->where('tenant_id', $tenant->id)
                ->where('user_id', $user->id)
                ->where('status', 'active')
                ->first();

            if ($existing) {
                return $existing;
            }
        }

        $active = AiConversation::query()
            ->where('tenant_id', $tenant->id)
            ->where('user_id', $user->id)
            ->where('status', 'active')
            ->latest('id')
            ->first();

        if ($active) {
            return $active;
        }

        return AiConversation::create([
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
            'status' => 'active',
        ]);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function buildVertexContents(AiConversation $conversation): array
    {
        $history = AiMessage::query()
            ->with('actionLogs')
            ->where('conversation_id', $conversation->id)
            ->orderByDesc('id')
            ->limit(self::HISTORY_CONTEXT_LIMIT)
            ->get()
            ->reverse()
            ->values();

        // Only attach binary image inlineData for the latest 2 user messages that have attachments
        $visionMessageIds = $history
            ->filter(fn (AiMessage $m) => $m->role === 'user' && is_array($m->attachments) && !empty($m->attachments))
            ->take(-2)
            ->pluck('id')
            ->all();

        $contents = [];
        foreach ($history as $msg) {
            $text = (string) $msg->content;
            $parts = [];

            if (
                $msg->role === 'assistant'
                && (str_starts_with(trim($text), '✅ تم التأكيد والتنفيذ بنجاح:') || str_starts_with(trim($text), 'تم إلغاء التنفيذ:'))
            ) {
                $text = '[إشعار نظام تلقائي بعد ضغط التاجر على الزر: ' . trim($text) . ']';
            }

            if ($msg->role === 'user' && is_array($msg->attachments) && !empty($msg->attachments)) {
                $imgNotes = array_map(
                    fn ($att, $i) => 'صورة رقم ' . ($att['index'] ?? ($i + 1)) . ': ' . ($att['path'] ?? ''),
                    $msg->attachments,
                    array_keys($msg->attachments)
                );
                $text .= "\n[صور مرفقة من التاجر: " . implode(' | ', $imgNotes) . ']';

                if (in_array($msg->id, $visionMessageIds, true)) {
                    foreach ($msg->attachments as $att) {
                        $inlinePart = $this->buildImageInlinePart($att['path'] ?? null);
                        if ($inlinePart !== null) {
                            $parts[] = $inlinePart;
                        }
                    }
                }
            }

            if ($msg->role === 'assistant' && is_array($msg->tool_calls)) {
                $notes = array_values(array_filter(array_map(
                    fn ($tc) => is_array($tc) ? ($tc['context_note'] ?? null) : null,
                    $msg->tool_calls
                )));
                if (!empty($notes)) {
                    $text .= "\n[مرجع داخلي للـ IDs من الأدوات: " . implode(' | ', $notes) . ']';
                }
            }

            if ($msg->role === 'assistant' && $msg->relationLoaded('actionLogs') && $msg->actionLogs->isNotEmpty()) {
                $actionStatuses = $msg->actionLogs->map(function (AiActionLog $log): string {
                    $label = match ($log->status) {
                        'executed' => 'تم التأكيد والتنفيذ بنجاح ✅',
                        'cancelled' => 'تم الإلغاء من التاجر ❌',
                        'failed' => 'فشل التنفيذ: ' . ($log->error_message ?: 'خطأ'),
                        default => 'معلّق بانتظار ضغط زر التأكيد ⏳',
                    };
                    return "#{$log->id} ({$log->summary}) => {$label}";
                })->all();
                $text .= "\n[حالة أزرار الإجراءات على هذه الرسالة: " . implode(' | ', $actionStatuses) . ']';
            }

            $parts[] = ['text' => $text];

            $contents[] = [
                'role' => $msg->role === 'assistant' ? 'model' : 'user',
                'parts' => $parts,
            ];
        }

        return $contents;
    }

    /**
     * Load a stored tenant upload image as a Vertex AI inlineData part for Vision inspection.
     *
     * @return array<string, mixed>|null
     */
    private function buildImageInlinePart(?string $relativePath): ?array
    {
        if (!is_string($relativePath) || $relativePath === '' || str_contains($relativePath, '..')) {
            return null;
        }

        $cleanPath = ltrim($relativePath, '/');
        if (!str_starts_with($cleanPath, 'ai-uploads/')) {
            return null;
        }

        try {
            $disk = Storage::disk('public');
            if (!$disk->exists($cleanPath)) {
                return null;
            }

            $bytes = $disk->get($cleanPath);
            if (!is_string($bytes) || $bytes === '' || strlen($bytes) > 4 * 1024 * 1024) {
                return null;
            }

            $ext = strtolower(pathinfo($cleanPath, PATHINFO_EXTENSION));
            $mime = match ($ext) {
                'webp' => 'image/webp',
                'png' => 'image/png',
                'gif' => 'image/gif',
                default => 'image/jpeg',
            };

            return [
                'inlineData' => [
                    'mimeType' => $mime,
                    'data' => base64_encode($bytes),
                ],
            ];
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Build a compact ID/name reference string from read/action tool results.
     *
     * @param  array<string, mixed>  $result
     */
    private function summarizeToolResultForContext(string $toolName, array $result, Tenant $tenant): ?string
    {
        $curr = match (strtoupper((string) ($tenant->base_currency ?? 'EGP'))) {
            'SAR' => 'ر.س',
            'USD' => '$',
            default => 'ج',
        };

        if ($toolName === 'search_products' && !empty($result['products']) && is_array($result['products'])) {
            $items = array_map(
                fn ($p) => '#' . ($p['id'] ?? '?') . ' ' . ($p['name'] ?? '') . ' (' . ($p['price'] ?? 0) . $curr . ')',
                array_slice($result['products'], 0, 8)
            );
            return 'منتجات: ' . implode('، ', $items);
        }

        if ($toolName === 'list_categories') {
            $parts = [];
            if (!empty($result['main_categories']) && is_array($result['main_categories'])) {
                $parts[] = 'أقسام رئيسية: ' . implode('، ', array_slice($result['main_categories'], 0, 12));
            }
            if (!empty($result['categories']) && is_array($result['categories'])) {
                $items = array_map(
                    fn ($c) => '#' . ($c['id'] ?? '?') . ' ' . ($c['name'] ?? ''),
                    array_slice($result['categories'], 0, 10)
                );
                $parts[] = 'أقسام فرعية: ' . implode('، ', $items);
            }
            return !empty($parts) ? implode(' | ', $parts) : null;
        }

        if ($toolName === 'search_orders' && !empty($result['orders']) && is_array($result['orders'])) {
            $items = array_map(
                fn ($o) => '#' . ($o['id'] ?? '?') . ' (مرجع ' . ($o['reference_number'] ?? '') . ')',
                array_slice($result['orders'], 0, 8)
            );
            return 'طلبات: ' . implode('، ', $items);
        }

        if ($toolName === 'get_order_details' && !empty($result['order']) && is_array($result['order'])) {
            $o = $result['order'];
            return 'تفاصيل طلب #' . ($o['id'] ?? '?') . ' (مرجع ' . ($o['reference_number'] ?? '') . ')';
        }

        if ($toolName === 'list_abandoned_carts' && !empty($result['carts']) && is_array($result['carts'])) {
            $items = array_map(
                fn ($c) => '#' . ($c['id'] ?? '?') . ' ' . ($c['customer_name'] ?? 'عميل') . ' (' . ($c['total'] ?? 0) . $curr . ')',
                array_slice($result['carts'], 0, 8)
            );
            return 'سلات متروكة: ' . implode('، ', $items);
        }

        if ($toolName === 'list_shipping_governorates' && !empty($result['governorates']) && is_array($result['governorates'])) {
            $items = array_map(
                fn ($g) => '#' . ($g['id'] ?? '?') . ' ' . ($g['name'] ?? ''),
                array_slice($result['governorates'], 0, 10)
            );
            return 'مناطق/محافظات: ' . implode('، ', $items);
        }

        if ($toolName === 'list_banners' && !empty($result['banners']) && is_array($result['banners'])) {
            $items = array_map(
                fn ($b) => '#' . ($b['id'] ?? '?') . ' ' . (($b['title'] ?? '') !== '' ? $b['title'] : 'بدون عنوان'),
                array_slice($result['banners'], 0, 10)
            );
            return 'بانرات: ' . implode('، ', $items);
        }

        if ($toolName === 'create_banner' && !empty($result['banner']) && is_array($result['banner'])) {
            $b = $result['banner'];
            return 'بانر جديد #' . ($b['id'] ?? '?') . ' ' . ($b['title'] ?? '');
        }

        if ($toolName === 'create_category' && !empty($result['category']) && is_array($result['category'])) {
            $c = $result['category'];
            return 'تصنيف جديد #' . ($c['id'] ?? '?') . ' ' . ($c['name'] ?? '');
        }

        if ($toolName === 'create_product' && !empty($result['product']) && is_array($result['product'])) {
            $p = $result['product'];
            return 'منتج جديد #' . ($p['id'] ?? '?') . ' ' . ($p['name'] ?? '');
        }

        return null;
    }

    private function looksLikePrematureExecutionClaim(string $text): bool
    {
        return (bool) preg_match(
            '/(?:تم\s+(?:تنفيذ|إضافة|إنشاء|تعديل|حذف|تحديث|حظر|تفعيل|تعطيل|إلغاء)\s+(?:الطلب|المنتج|القسم|الكوبون|البانر|الرقم|القالب|الصفحة|العملية).*?(?:بنجاح|بالفعل)|✅\s*تم)/u',
            $text
        );
    }

    /**
     * Detect when the model claims to have staged/executed an action without actually calling any tool.
     */
    private function looksLikeHallucinatedAction(string $text): bool
    {
        if (trim($text) === '') {
            return false;
        }

        return (bool) preg_match(
            '/(?:✅\s*تم التأكيد والتنفيذ بنجاح|تم التأكيد والتنفيذ بنجاح\s*:|(?<!\[)\[(?:CONFIRM|CANCEL):\d+\]|جهزت(?:لك)?\s+(?:طلب|تعديل|حذف)|محتاج تأكيدك عشان|زرار(?:ين)?\s*[«"]?تأكيد|تم\s+(?:رفع|تعديل|تغيير|حذف|إزالة|إضافة|إنشاء|تحديث|ضبط|تفعيل|إيقاف|ربط)\s+(?:[«"\x{0600}-\x{06FF}].{0,60}?(?:بنجاح|للمتجر|في\s+قسم|بسعر|بمخزون|لـ)|اسم|لوجو|شعار|الصورة|البانر|القسم|التصنيف|المنتج|السعر|المخزون|الكوبون|البيكسل|الشحن)|أنا\s+ضفت\s+(?:المنتج|القسم|التصنيف|البانر|اللوجو|«|")|زودت\s+سعر|قللت\s+المخزون|هعدل\s+(?:كوبون|سعر|منتج|قسم|بانر))/u',
            $text
        );
    }

    /**
     * Detect when the model lists candidate products/prices without calling search_products.
     */
    private function looksLikeHallucinatedProductList(string $text): bool
    {
        if (trim($text) === '') {
            return false;
        }

        $priceMatches = preg_match_all('/(?:السعر\s*:|\b\d+\s*(?:جنيه|ريال))/u', $text);
        if ($priceMatches >= 2 && preg_match('/(?:أكتر من منتج|توضحل?ي|تقصد أنهي|أي واحد|المنتجات المتاحة)/u', $text)) {
            return true;
        }

        return false;
    }

    private function looksLikeStuckMissingFieldLoop(string $text): bool
    {
        return (bool) preg_match('/محتاج عنوان لصفحة الهبوط/u', $text);
    }

    private function looksLikeFalseNoAccessClaim(string $text): bool
    {
        if (trim($text) === '') {
            return false;
        }

        return (bool) preg_match(
            '/(?:ما\s*عنديش|معنديش|ليس\s+لدي|لا\s+أملك|مقدرش|لا\s+أستطيع)\s+(?:صلاحية|إمكانية|أشوف|معرفة|رؤية).*?(?:المنتجات|أسماء\s+المنتجات|منتجات\s+المتجر)/u',
            $text
        );
    }

    /**
     * Extract [[NAV:/admin/path|Label]] markers into nav_links array and strip them from text.
     *
     * @return array{0: string, 1: array<int, array{url: string, label: string}>}
     */
    public function extractNavLinks(string $text): array
    {
        $links = [];
        $seenUrls = [];

        $prepared = preg_replace('/\[\[(?:CONFIRM|CANCEL|ACTION):[^\]]*\]\]/iu', '', $text) ?? $text;
        $prepared = preg_replace('/\[(?:CONFIRM|CANCEL|ACTION):\s*\d*[^\]]*\]/iu', '', $prepared) ?? $prepared;
        $prepared = preg_replace('/\[(?:حالة أزرار الإجراءات|مرجع داخلي|صور مرفقة من التاجر|إشعار نظام تلقائي)[^\]]*\]/u', '', $prepared) ?? $prepared;
        $prepared = preg_replace('/^[ \t]*✅?\s*تم التأكيد والتنفيذ بنجاح\s*:.*$/mu', '', $prepared) ?? $prepared;
        $prepared = preg_replace('/^[ \t]*تم إلغاء التنفيذ\s*:.*$/mu', '', $prepared) ?? $prepared;
        $prepared = preg_replace('/^[^\n]*(?:ما\s*استدعتش\s*الأداة|لم\s*أستدعِ?\s*الأداة)[^\n]*$/mu', '', $prepared) ?? $prepared;
        $prepared = preg_replace('/\(?\s*ai-uploads\/[^\s\)\]]+\s*\)?/iu', '', $prepared) ?? $prepared;
        $prepared = preg_replace('/[:：]\s*(?=\[\[NAV:)/u', ' ', $prepared) ?? $prepared;

        $internalReplacements = [
            '/\bprice_before\b/iu' => 'سعر قبل الخصم',
            '/\bprice_after\b/iu' => 'سعر البيع',
            '/\bstarts_at\b/iu' => 'تاريخ البدء',
            '/\bprimary_color\b/iu' => 'اللون الأساسي',
            '/\bsecondary_color\b/iu' => 'اللون الثانوي',
            '/\bbackground_color\b/iu' => 'لون الخلفية',
            '/\bintegration_id\b/iu' => 'معرّف الربط',
            '/\biframe_id\b/iu' => 'معرّف الإطار',
            '/\bhmac_secret\b/iu' => 'المفتاح السري',
            '/\bapi_key\b/iu' => 'مفتاح الربط',
            '/\baccess_token\b/iu' => 'رمز الوصول',
            '/\bpixel_id\b/iu' => 'رقم البيكسل',
            '/\bServer Error\b/i' => 'خطأ مؤقت في الخادم',
            '/\(pending\)/i' => '(في الانتظار)',
            '/\(confirmed\)/i' => '(مؤكد)',
            '/\(shipped\)/i' => '(قيد الشحن)',
            '/\(delivered\)/i' => '(تم التسليم)',
            '/\(cancelled\)/i' => '(ملغي)',
            '/\(phone\)/i' => '(هاتف)',
        ];
        $prepared = preg_replace(array_keys($internalReplacements), array_values($internalReplacements), $prepared) ?? $prepared;

        $cleaned = preg_replace_callback(
            '/\[\[NAV:([^|\]]+)\|([^\]]+)\]\]/u',
            function (array $matches) use (&$links, &$seenUrls): string {
                $url = trim($matches[1]);
                $label = trim($matches[2]);
                if ($url !== '' && str_starts_with($url, '/') && !isset($seenUrls[$url])) {
                    $seenUrls[$url] = true;
                    $links[] = [
                        'url' => $url,
                        'label' => $label !== '' ? $label : $url,
                    ];
                }

                return '';
            },
            $prepared
        );

        $cleaned = preg_replace('/^[ \t]*(?:[*\-•+]|\d+\.)[ \t]*$/mu', '', (string) $cleaned);
        $cleaned = preg_replace("/\n{3,}/", "\n\n", trim((string) $cleaned));
        $cleaned = preg_replace('/[:：]\s*$/u', '', (string) $cleaned);

        return [trim((string) $cleaned), $links];
    }

    private function formatConversation(AiConversation $conversation): array
    {
        return [
            'id' => $conversation->id,
            'status' => $conversation->status,
            'title' => $conversation->title,
            'message_count' => (int) $conversation->message_count,
            'actions_count' => (int) $conversation->actions_count,
            'last_message_at' => $conversation->last_message_at?->toIso8601String(),
        ];
    }

    private function formatMessage(AiMessage $message): array
    {
        return [
            'id' => $message->id,
            'role' => $message->role,
            'content' => $message->content,
            'nav_links' => $message->nav_links ?? [],
            'attachments' => $message->attachments ?? [],
            'rating' => $message->rating,
            'actions' => $message->relationLoaded('actionLogs')
                ? $message->actionLogs->map(fn (AiActionLog $log) => $this->formatActionLog($log))->values()->all()
                : [],
            'created_at' => $message->created_at?->toIso8601String(),
        ];
    }

    private function formatActionLog(AiActionLog $log): array
    {
        return [
            'id' => $log->id,
            'action_type' => $log->action_type,
            'entity_type' => $log->entity_type,
            'entity_id' => $log->entity_id,
            'summary' => $log->summary,
            'status' => $log->status,
            'requires_confirmation' => (bool) $log->requires_confirmation,
            'before_data' => $log->before_data,
            'after_data' => $log->after_data,
            'preview_image_url' => $this->resolveActionPreviewImage($log),
            'target_url' => $log->target_url,
            'error_message' => $log->error_message,
            'confirmed_at' => $log->confirmed_at?->toIso8601String(),
        ];
    }

    private function resolveActionPreviewImage(AiActionLog $log): ?string
    {
        $candidates = [];
        foreach ([$log->before_data, $log->after_data] as $data) {
            if (!is_array($data)) {
                continue;
            }
            foreach (['main_image_path', 'image_url', 'image_path', 'logo', 'logo_path', 'receipt_path'] as $key) {
                if (!empty($data[$key]) && is_string($data[$key])) {
                    $candidates[] = trim($data[$key]);
                }
            }
        }

        foreach ($candidates as $path) {
            if ($path === '') {
                continue;
            }
            return Product::resolveImageUrl($path);
        }

        return null;
    }
}
