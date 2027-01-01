<?php

namespace App\Services\Ai;

use App\Models\BlacklistRecord;
use App\Models\Setting;
use App\Models\StorefrontAiConversation;
use App\Models\StorefrontAiMessage;
use App\Models\Tenant;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

class StorefrontSalesAiService
{
    private const MAX_TOOL_ROUNDS = 5;
    private const HISTORY_LIMIT = 14;
    private const MAX_MESSAGE_LENGTH = 500;
    private const PERSONA_ROTATION_HOURS = 2;

    public function __construct(
        private readonly VertexAiService $vertexAi,
        private readonly StorefrontSalesToolExecutor $toolExecutor
    ) {}

    public function isEnabledForTenant(Tenant $tenant): bool
    {
        $globalEnabled = (string) Setting::getGlobal('sales_chat_global_enabled', '1') !== '0';
        if (!$globalEnabled) {
            return false;
        }

        return (string) Setting::get('sales_chat_enabled', '1', $tenant->id) !== '0';
    }

    public function getLimits(): array
    {
        return [
            'per_minute' => max(2, (int) Setting::getGlobal('sales_chat_limit_per_minute', 15)),
            'per_session' => max(5, (int) Setting::getGlobal('sales_chat_limit_per_session', 25)),
            'per_ip_daily' => max(10, (int) Setting::getGlobal('sales_chat_limit_per_ip_daily', 40)),
            'per_tenant_daily' => max(20, (int) Setting::getGlobal('sales_chat_limit_per_tenant_daily', 300)),
        ];
    }

    private function resolveVisitorPersona(Tenant $tenant, string $cleanToken, bool $forceRotate = false): array
    {
        $customNamesRaw = Setting::get('sales_chat_persona_names', '["سارة","سعاد","زينب"]', $tenant->id);
        $customNames = is_array($customNamesRaw) ? $customNamesRaw : (json_decode((string) $customNamesRaw, true) ?: []);
        $personas = StorefrontSalesDialectResolver::getPersonasForTenant($tenant->id, $customNames);
        $cacheKey = "sf_chat_persona_{$tenant->id}_{$cleanToken}";

        if (!$forceRotate) {
            $cached = Cache::get($cacheKey);
            if (is_array($cached) && !empty($cached['name'])) {
                return $cached;
            }
        }

        // تثبيت نفس البائعة طالما لم تمر ساعتان منذ آخر محادثة لنفس الزائر
        $previous = StorefrontAiConversation::query()
            ->where('tenant_id', $tenant->id)
            ->where('visitor_token', $cleanToken)
            ->latest('id')
            ->first();

        $chosen = null;
        if ($previous) {
            $lastActivity = $previous->last_message_at ?? $previous->updated_at ?? $previous->created_at;
            if (!$forceRotate && $lastActivity && $lastActivity->gt(now()->subHours(self::PERSONA_ROTATION_HOURS))) {
                $chosen = [
                    'name' => $previous->persona_name,
                    'avatar' => $previous->persona_avatar ?: ($personas[0]['avatar'] ?? '/images/sales-avatars/sara.jpg'),
                ];
            } elseif (count($personas) > 1) {
                $alternatives = array_values(array_filter($personas, fn ($p) => $p['name'] !== $previous->persona_name));
                if (!empty($alternatives)) {
                    $chosen = $alternatives[array_rand($alternatives)];
                }
            }
        }

        if (!$chosen) {
            $chosen = $personas[array_rand($personas)];
        }

        Cache::put($cacheKey, $chosen, now()->addHours(self::PERSONA_ROTATION_HOURS));

        return $chosen;
    }

    public function getOrCreateConversation(Tenant $tenant, string $visitorToken, ?string $ip = null): StorefrontAiConversation
    {
        $cleanToken = substr(preg_replace('/[^a-zA-Z0-9_-]/', '', $visitorToken), 0, 64);
        if ($cleanToken === '') {
            $cleanToken = Str::random(32);
        }

        $conversation = StorefrontAiConversation::query()
            ->where('tenant_id', $tenant->id)
            ->where('visitor_token', $cleanToken)
            ->where('status', 'active')
            ->latest('id')
            ->first();

        if ($conversation) {
            return $conversation;
        }

        $dialectMeta = StorefrontSalesDialectResolver::resolve($tenant);
        $chosen = $this->resolveVisitorPersona($tenant, $cleanToken);

        return StorefrontAiConversation::create([
            'tenant_id' => $tenant->id,
            'visitor_token' => $cleanToken,
            'persona_name' => $chosen['name'],
            'persona_avatar' => $chosen['avatar'],
            'dialect' => $dialectMeta['dialect'],
            'currency' => $dialectMeta['currency'],
            'status' => 'active',
            'ip_address' => $ip,
            'message_count' => 0,
            'off_topic_count' => 0,
        ]);
    }

    public function getInitState(Tenant $tenant, string $visitorToken, ?string $ip = null): array
    {
        $enabled = $this->isEnabledForTenant($tenant);
        $dialectMeta = StorefrontSalesDialectResolver::resolve($tenant);
        $storeName = (string) Setting::get('store_name', $tenant->name ?? 'المتجر', $tenant->id);
        $accentColor = (string) Setting::get('sales_chat_color', Setting::get('primary_color', '#e11d48', $tenant->id), $tenant->id);

        if (!$enabled) {
            return ['enabled' => false];
        }

        $cleanToken = substr(preg_replace('/[^a-zA-Z0-9_-]/', '', $visitorToken), 0, 64);
        if ($cleanToken === '') {
            $cleanToken = Str::random(32);
        }

        // عدم إنشاء صف جديد في قاعدة البيانات عند فتح الصفحة فقط (الإنشاء عند أول رسالة حقيقية)
        $conversation = StorefrontAiConversation::query()
            ->where('tenant_id', $tenant->id)
            ->where('visitor_token', $cleanToken)
            ->where('status', 'active')
            ->latest('id')
            ->first();

        if ($conversation) {
            $personaName = $conversation->persona_name;
            $personaAvatar = $conversation->persona_avatar ?: '/images/sales-avatars/sara.jpg';
            $messages = $conversation->messages()
                ->orderByDesc('id')
                ->limit(40)
                ->get()
                ->reverse()
                ->map(fn (StorefrontAiMessage $m) => $this->formatMessage($m))
                ->values()
                ->all();
            $msgCount = (int) $conversation->message_count;
        } else {
            $persona = $this->resolveVisitorPersona($tenant, $cleanToken);
            $personaName = $persona['name'];
            $personaAvatar = $persona['avatar'] ?: '/images/sales-avatars/sara.jpg';
            $messages = [];
            $msgCount = 0;
        }

        $customWelcome = trim((string) Setting::get('sales_chat_welcome_message', '', $tenant->id));
        $welcome = $customWelcome !== ''
            ? str_replace(['{persona}', '{store}', '{name}'], [$personaName, $storeName, ''], $customWelcome)
            : str_replace(['{persona}', '{store}', '{name}'], [$personaName, $storeName, ''], $dialectMeta['welcome_template']);

        $limits = $this->getLimits();

        return [
            'enabled' => true,
            'visitor_token' => $cleanToken,
            'persona_name' => $personaName,
            'persona_avatar' => $personaAvatar,
            'store_name' => $storeName,
            'dialect' => $dialectMeta['dialect'],
            'currency' => $dialectMeta['currency'],
            'accent_color' => $accentColor ?: '#e11d48',
            'welcome_message' => trim(preg_replace('/\s+/', ' ', $welcome)),
            'quick_replies' => $dialectMeta['quick_replies'],
            'messages' => $messages,
            'remaining_session_messages' => max(0, $limits['per_session'] - $msgCount),
            'allow_orders' => (string) Setting::get('sales_chat_allow_orders', '1', $tenant->id) !== '0',
            'whatsapp' => (string) Setting::get('whatsapp', '', $tenant->id),
        ];
    }

    public function startNewConversation(Tenant $tenant, string $visitorToken, ?string $ip = null): array
    {
        $cleanToken = substr(preg_replace('/[^a-zA-Z0-9_-]/', '', $visitorToken), 0, 64);
        if ($cleanToken === '') {
            $cleanToken = Str::random(32);
        }

        $lastConv = StorefrontAiConversation::query()
            ->where('tenant_id', $tenant->id)
            ->where('visitor_token', $cleanToken)
            ->latest('id')
            ->first();

        StorefrontAiConversation::query()
            ->where('tenant_id', $tenant->id)
            ->where('visitor_token', $cleanToken)
            ->where('status', 'active')
            ->update(['status' => 'closed']);

        if ($lastConv) {
            $lastActivity = $lastConv->last_message_at ?? $lastConv->updated_at ?? $lastConv->created_at;
            if ($lastActivity && $lastActivity->lte(now()->subHours(self::PERSONA_ROTATION_HOURS))) {
                Cache::forget("sf_chat_persona_{$tenant->id}_{$cleanToken}");
                $this->resolveVisitorPersona($tenant, $cleanToken, true);
            }
        }

        return $this->getInitState($tenant, $cleanToken, $ip);
    }

    /**
     * @param  array<int, array<string, mixed>>  $cartItems
     */
    public function handleMessage(
        Tenant $tenant,
        string $visitorToken,
        string $userText,
        ?string $ip = null,
        array $cartItems = [],
        ?int $currentProductId = null
    ): array {
        $dialectMeta = StorefrontSalesDialectResolver::resolve($tenant);
        $isSaudi = $dialectMeta['dialect'] === 'sa';

        if (!$this->isEnabledForTenant($tenant)) {
            return ['ok' => false, 'status' => 403, 'error' => $isSaudi ? 'الشات غير مفعل حالياً.' : 'الشات غير مفعل حالياً.'];
        }

        $cleanText = trim($userText);
        if ($cleanText === '') {
            return ['ok' => false, 'status' => 422, 'error' => $isSaudi ? 'اكتبي رسالتك الأول يا قمر.' : 'اكتبي رسالتك الأول يا قمر.'];
        }

        if (mb_strlen($cleanText) > self::MAX_MESSAGE_LENGTH) {
            return [
                'ok' => false,
                'status' => 422,
                'error' => $isSaudi ? 'الرسالة طويلة شوي، اختصريها في أقل من 500 حرف.' : 'الرسالة طويلة شوية، اختصريها في أقل من 500 حرف.',
            ];
        }

        // فحص حظر الـ IP في قائمة الحظر الخاصة بالتاجر
        if ($this->isIpBlacklisted($tenant->id, $ip)) {
            return [
                'ok' => false,
                'status' => 403,
                'error' => $isSaudi ? 'عذراً، لا يمكن استخدام المحادثة من هذا الاتصال.' : 'عذراً، مش متاح استخدام الشات من الاتصال ده حالياً.',
            ];
        }

        $conversation = $this->getOrCreateConversation($tenant, $visitorToken, $ip);
        if ($conversation->status === 'blocked') {
            return [
                'ok' => false,
                'status' => 403,
                'error' => $isSaudi ? 'تم إيقاف المحادثة مؤقتاً.' : 'تم إيقاف المحادثة مؤقتاً.',
            ];
        }

        // ─── طبقة حماية ضد السبام وتضييع الوقت (قبل استدعاء Vertex AI) ───
        $limits = $this->getLimits();

        // 1. رسائل عشوائية / حروف مكررة / رموز فقط
        if ($this->isJunkMessage($cleanText)) {
            return [
                'ok' => false,
                'status' => 429,
                'spam_blocked' => true,
                'error' => $isSaudi
                    ? 'اكتبي سؤالك بشكل واضح عن المنتجات أو المقاسات وأنا أساعدك فوراً 🌸'
                    : 'اكتبي سؤالك بوضوح عن المنتجات أو الأكواد أو الشحن وأنا هساعدك فوراً 🌸',
            ];
        }

        // 2. تكرار نفس الرسالة 3 مرات متتالية
        $lastUserMsgs = $conversation->messages()
            ->where('role', 'user')
            ->orderByDesc('id')
            ->limit(2)
            ->pluck('content')
            ->all();
        if (count($lastUserMsgs) === 2 && mb_strtolower(trim($lastUserMsgs[0])) === mb_strtolower($cleanText) && mb_strtolower(trim($lastUserMsgs[1])) === mb_strtolower($cleanText)) {
            return [
                'ok' => false,
                'status' => 429,
                'spam_blocked' => true,
                'error' => $isSaudi
                    ? 'وصلتني نفس الرسالة قبل شوي، وضحي لي وش تحتاجين بالتحديد وأنا حاضرة.'
                    : 'نفس الرسالة وصلتني حالا، قوليلي بس محتاجة إيه بالظبط وأنا تحت أمرك.',
            ];
        }

        // 3. حد الجلسة الواحدة
        if ($conversation->message_count >= $limits['per_session']) {
            return [
                'ok' => false,
                'status' => 429,
                'limit_reached' => true,
                'error' => $isSaudi
                    ? 'وصلتي للحد الأقصى لهذه المحادثة. تقدرين تكملين طلبك من السلة أو تتواصلين معنا واتساب 🌷'
                    : 'وصلتي للحد الأقصى للمحادثة دي. تقدري تكملي أوردرك من السلة أو تكلمينا واتساب 🌷',
            ];
        }

        // 4. حد الدقيقة لكل IP / زائر (يرجع queued_retry ليتم إعادة الإرسال تلقائياً من الطابور)
        $minKey = "sf_chat_min_{$tenant->id}_" . md5(($ip ?: 'noip') . '_' . $conversation->visitor_token);
        $minCount = (int) Cache::get($minKey, 0);
        if ($minCount >= $limits['per_minute']) {
            return [
                'ok' => false,
                'status' => 429,
                'spam_blocked' => true,
                'queued_retry' => true,
                'retry_after' => 4,
                'error' => $isSaudi
                    ? 'جاري تجهيز الرد...'
                    : 'جاري تجهيز الرد...',
            ];
        }

        // 5. حد يومي لكل IP على نفس المتجر (يمنع التحايل بتصفير localStorage)
        if ($ip) {
            $ipDailyCount = StorefrontAiMessage::query()
                ->where('tenant_id', $tenant->id)
                ->where('role', 'user')
                ->where('created_at', '>=', now()->startOfDay())
                ->whereHas('conversation', fn ($q) => $q->where('ip_address', $ip))
                ->count();
            if ($ipDailyCount >= $limits['per_ip_daily']) {
                return [
                    'ok' => false,
                    'status' => 429,
                    'limit_reached' => true,
                    'error' => $isSaudi
                        ? 'وصلتي للحد اليومي للرسائل، تقدرين تتصفحين المتجر وتطلبين مباشرة أو تكلمينا واتساب.'
                        : 'وصلتي للحد اليومي للرسائل، تقدري تكملي تصفح وتطلبي من المتجر مباشرة أو تكلمينا واتساب.',
                ];
            }
        }

        // 6. حد يومي إجمالي للمتجر
        $tenantDailyCount = StorefrontAiMessage::query()
            ->where('tenant_id', $tenant->id)
            ->where('role', 'user')
            ->where('created_at', '>=', now()->startOfDay())
            ->count();
        if ($tenantDailyCount >= $limits['per_tenant_daily']) {
            return [
                'ok' => false,
                'status' => 429,
                'limit_reached' => true,
                'error' => $isSaudi
                    ? 'المساعدة مشغولة حالياً بكثرة الطلبات، تقدرين تتسوقين مباشرة أو تتواصلين معنا واتساب.'
                    : 'البائعة مشغولة حالياً بضغط الرسائل، تقدري تطلبي مباشرة من المتجر أو تكلمينا واتساب.',
            ];
        }

        Cache::put($minKey, $minCount + 1, 65);

        // حفظ رسالة العميل
        $userMsg = StorefrontAiMessage::create([
            'conversation_id' => $conversation->id,
            'tenant_id' => $tenant->id,
            'role' => 'user',
            'content' => $cleanText,
        ]);

        $conversation->increment('message_count');
        $conversation->update([
            'last_message_at' => now(),
            'ip_address' => $ip ?: $conversation->ip_address,
        ]);

        // تجهيز السياق وتاريخ المحادثة
        $history = $conversation->messages()
            ->orderByDesc('id')
            ->limit(self::HISTORY_LIMIT)
            ->get()
            ->reverse()
            ->values();

        $contents = [];
        foreach ($history as $msg) {
            $text = (string) $msg->content;
            if ($msg->role === 'assistant' && is_array($msg->rich_payload) && !empty($msg->rich_payload['products'])) {
                $listed = [];
                foreach (array_values($msg->rich_payload['products']) as $idx => $p) {
                    $num = $idx + 1;
                    $pid = $p['id'] ?? '';
                    $pname = $p['name'] ?? '';
                    $pprice = $p['price'] ?? '';
                    $psym = $p['currency_symbol'] ?? '';
                    $listed[] = "{$num}) #{$pid} {$pname} ({$pprice} {$psym})";
                }
                if (!empty($listed)) {
                    $text .= "\n[المنتجات الظاهرة للعميل بالترتيب: " . implode(' | ', $listed) . ']';
                }
            }
            $contents[] = [
                'role' => $msg->role === 'assistant' ? 'model' : 'user',
                'parts' => [['text' => $text]],
            ];
        }

        $systemPrompt = $this->buildSystemPrompt($tenant, $conversation, $dialectMeta, $cartItems, $currentProductId);
        $declarations = $this->toolExecutor->getToolDeclarations();

        $mergedUi = [
            'products' => [],
            'images' => [],
            'product_link' => null,
            'cart_actions' => [],
            'order_summary' => null,
            'order_created' => null,
        ];
        $executedTools = [];
        $finalText = '';
        $totalLatency = 0;
        $totalTokensIn = 0;
        $totalTokensOut = 0;
        $modelUsed = null;

        $aiFailed = false;
        $aiErrorCode = null;

        for ($round = 0; $round < self::MAX_TOOL_ROUNDS; $round++) {
            $aiRes = $this->vertexAi->generateContent(
                systemInstruction: $systemPrompt,
                contents: $contents,
                functionDeclarations: $declarations,
                temperature: 0.4,
                maxOutputTokens: 1024,
                thinkingBudget: 0
            );

            $totalLatency += (int) ($aiRes['latency_ms'] ?? 0);
            $totalTokensIn += (int) ($aiRes['tokens_in'] ?? 0);
            $totalTokensOut += (int) ($aiRes['tokens_out'] ?? 0);
            $modelUsed = $aiRes['model_used'] ?? $modelUsed;

            if (!$aiRes['success']) {
                $aiFailed = true;
                $aiErrorCode = (string) ($aiRes['error_code'] ?? 'api_error');
                break;
            }

            $calls = $aiRes['function_calls'] ?? [];
            if (empty($calls)) {
                $finalText = trim((string) ($aiRes['text'] ?? ''));
                break;
            }

            $contents[] = [
                'role' => 'model',
                'parts' => $aiRes['raw_parts'],
            ];

            $responseParts = [];
            foreach ($calls as $call) {
                $toolName = (string) ($call['name'] ?? '');
                $toolArgs = is_array($call['args'] ?? null) ? $call['args'] : [];
                $executedTools[] = ['name' => $toolName, 'args' => $toolArgs];

                $exec = $this->toolExecutor->execute($tenant, $toolName, $toolArgs, [
                    'ip' => $ip,
                    'persona_name' => $conversation->persona_name,
                    'conversation_id' => $conversation->id,
                ]);

                $this->mergeUiPayload($mergedUi, $exec['ui'] ?? []);

                if (!empty($exec['ui']['meta'])) {
                    $meta = $exec['ui']['meta'];
                    $conversation->update([
                        'order_id' => $meta['order_id'] ?? $conversation->order_id,
                        'order_reference' => $meta['order_reference'] ?? $conversation->order_reference,
                        'customer_name' => $meta['customer_name'] ?? $conversation->customer_name,
                        'customer_phone' => $meta['customer_phone'] ?? $conversation->customer_phone,
                    ]);
                }

                $responseParts[] = [
                    'functionResponse' => [
                        'name' => $toolName,
                        'response' => ['content' => $exec['result']],
                    ],
                ];
            }

            $contents[] = [
                'role' => 'user',
                'parts' => $responseParts,
            ];
        }

        // عند فشل خدمة الذكاء الاصطناعي: تراجع نظيف بدون تلويث قاعدة البيانات أو خصم الحصة أو إرفاق منتجات عشوائية
        if ($aiFailed) {
            try {
                $userMsg->delete();
                $freshCount = max(0, (int) $conversation->fresh()->message_count - 1);
                $conversation->update(['message_count' => $freshCount]);
            } catch (\Throwable $e) {
            }

            $rawWa = trim((string) Setting::get('whatsapp', '', $tenant->id));
            $waDigits = preg_replace('/[^0-9]/', '', $rawWa);
            $waFallback = null;
            if ($waDigits && strlen($waDigits) >= 9) {
                if (!$isSaudi && str_starts_with($waDigits, '01') && strlen($waDigits) === 11) {
                    $waDigits = '2' . $waDigits;
                } elseif ($isSaudi && str_starts_with($waDigits, '05') && strlen($waDigits) === 10) {
                    $waDigits = '966' . substr($waDigits, 1);
                }
                $waUrl = 'https://wa.me/' . $waDigits . '?text=' . rawurlencode("مرحباً، كنت أسأل من المتجر: {$cleanText}");
                $waFallback = [
                    'url' => $waUrl,
                    'phone' => $rawWa,
                    'label' => $isSaudi ? 'تواصل معنا على واتساب الآن' : 'كلمنا على واتساب مباشرة',
                ];
            }

            if ($waFallback) {
                $fallbackMsg = $isSaudi
                    ? 'عذراً، المساعدة الآلية متوقفة مؤقتاً حالياً. تقدر تتواصل معنا مباشرة على واتساب وسنرد عليك فوراً!'
                    : 'معلش، الشات الآلي فيه عطل مؤقت حالياً. تقدر تكلمنا مباشرة على واتساب وهنرد عليك فوراً!';
            } else {
                $fallbackMsg = $isSaudi
                    ? 'عذراً، المساعدة الآلية متوقفة مؤقتاً حالياً. تقدر تتصفح المنتجات وتطلب مباشرة من المتجر.'
                    : 'معلش، الشات الآلي فيه عطل مؤقت حالياً. تقدر تتصفح المنتجات وتطلب مباشرة من المتجر.';
            }

            return [
                'ok' => true,
                'ai_failed' => true,
                'error_code' => $aiErrorCode,
                'message' => [
                    'id' => 0,
                    'role' => 'assistant',
                    'content' => $fallbackMsg,
                    'rich_payload' => $waFallback ? ['whatsapp_fallback' => $waFallback] : null,
                    'created_at' => now()->format('H:i'),
                ],
                'remaining_session_messages' => max(0, $limits['per_session'] - (int) $conversation->fresh()->message_count),
            ];
        }

        // تنظيف القوائم المكررة
        if (!empty($mergedUi['products'])) {
            $mergedUi['products'] = collect($mergedUi['products'])->unique('id')->take(6)->values()->all();
        }
        if (!empty($mergedUi['images'])) {
            $mergedUi['images'] = collect($mergedUi['images'])->unique('url')->take(6)->values()->all();
        }

        // صمام أمان: لو الموديل رد بدون استدعاء أداة رغم إن نية العميلة واضحة لعرض المنتجات أو طلب أوردر عام
        $isOrderIntentOnly = empty($cartItems) && $this->isOrderIntentWithoutProduct($cleanText);
        if (empty($mergedUi['products']) && empty($mergedUi['images']) && empty($executedTools) && ($isOrderIntentOnly || $this->shouldAutoAttachProducts($cleanText))) {
            $isBest = $this->isBestsellersQuery($cleanText);
            if ($isOrderIntentOnly) {
                $autoArgs = [
                    'query' => '',
                    'sort_by' => 'bestsellers',
                    'limit' => 1,
                ];
                $takeLimit = 1;
            } else {
                $autoArgs = [
                    'query' => $this->extractQuickProductQuery($cleanText),
                    'limit' => $isBest ? 3 : 4,
                ];
                if ($isBest) {
                    $autoArgs['sort_by'] = 'bestsellers';
                } elseif ($this->isOffersQuery($cleanText)) {
                    $autoArgs['only_offers'] = true;
                }
                $takeLimit = $isBest ? 3 : 4;
            }
            $autoSearch = $this->toolExecutor->execute($tenant, 'search_products', $autoArgs);
            if (!empty($autoSearch['ui']['products'])) {
                $mergedUi['products'] = collect($autoSearch['ui']['products'])->unique('id')->take($takeLimit)->values()->all();
            }
        }

        $finalText = $this->sanitizeAssistantText($finalText);
        if ($finalText === '') {
            if (!empty($mergedUi['products'])) {
                $firstP = $mergedUi['products'][0];
                $pName = $firstP['name'] ?? 'المنتج';
                $pPrice = (int) round((float) ($firstP['price'] ?? 0));
                $pSym = $firstP['currency_symbol'] ?? $dialectMeta['currency_symbol'];
                $pDisc = (int) ($firstP['discount_percent'] ?? 0);
                $discTxt = $pDisc > 0 ? " (عليه خصم {$pDisc}%)" : '';
                $finalText = $isSaudi
                    ? "أبشري! هذا «{$pName}» بسعر {$pPrice} {$pSym}{$discTxt}. تقدر تختار اللون أو المقاس أو الكود المطلوب وأكملك الطلب، ولو تبغى منتج ثاني قول لي!"
                    : "تحت أمرك! ده «{$pName}» بسعر {$pPrice} {$pSym}{$discTxt}. لو حابب تطلب قولي اللون أو المقاس أو الكود وهكملك الأوردر فوراً، ولو عايز منتج تاني غيره قوليلي!";
            } else {
                $finalText = $isSaudi
                    ? 'أبشري، هذي الصور المتاحة، وتقدر تشوف باقي الأكواد من الرابط وتقول لي الكود وأكملك الطلب فوراً.'
                    : 'تحت أمرك، دي الصور المتاحة، وتقدر تشوف باقي الأكواد من اللينك وتقولي الكود هنا وأنا هكملك الأوردر فوراً.';
            }
        }

        $assistantMsg = StorefrontAiMessage::create([
            'conversation_id' => $conversation->id,
            'tenant_id' => $tenant->id,
            'role' => 'assistant',
            'content' => $finalText,
            'rich_payload' => $this->compactUiPayload($mergedUi),
            'tool_calls' => $executedTools ?: null,
            'latency_ms' => $totalLatency,
            'tokens_in' => $totalTokensIn ?: null,
            'tokens_out' => $totalTokensOut ?: null,
            'model_used' => $modelUsed,
        ]);

        return [
            'ok' => true,
            'message' => $this->formatMessage($assistantMsg),
            'remaining_session_messages' => max(0, $limits['per_session'] - (int) $conversation->fresh()->message_count),
        ];
    }

    /**
     * استقبال رسالة صوتية من العميلة وتفريغها ثم تمريرها لمحرك المبيعات.
     *
     * @param  array<int, array<string, mixed>>  $cartItems
     */
    public function handleVoiceMessage(
        Tenant $tenant,
        string $visitorToken,
        string $audioBytes,
        string $mimeType,
        ?string $ip = null,
        array $cartItems = [],
        ?int $currentProductId = null
    ): array {
        $dialectMeta = StorefrontSalesDialectResolver::resolve($tenant);
        $isSaudi = $dialectMeta['dialect'] === 'sa';

        if (!$this->isEnabledForTenant($tenant)) {
            return ['ok' => false, 'status' => 403, 'error' => 'الشات غير مفعل حالياً.'];
        }

        if ($audioBytes === '' || strlen($audioBytes) < 100) {
            return [
                'ok' => false,
                'status' => 422,
                'error' => $isSaudi ? 'الصوت فاضي يا قمر، جربي تسجلين مرة ثانية.' : 'الريكورد فاضي يا قمر، جربي تسجلي تاني.',
            ];
        }

        if ($this->isIpBlacklisted($tenant->id, $ip)) {
            return [
                'ok' => false,
                'status' => 403,
                'error' => $isSaudi ? 'عذراً، لا يمكن استخدام المحادثة من هذا الاتصال.' : 'عذراً، مش متاح استخدام الشات من الاتصال ده حالياً.',
            ];
        }

        $conversation = $this->getOrCreateConversation($tenant, $visitorToken, $ip);
        if ($conversation->status === 'blocked') {
            return [
                'ok' => false,
                'status' => 403,
                'error' => 'تم إيقاف المحادثة مؤقتاً.',
            ];
        }

        // فحص حدود السبام قبل تفريغ الصوت لتجنب استهلاك Vertex AI
        $limits = $this->getLimits();
        if ($conversation->message_count >= $limits['per_session']) {
            return [
                'ok' => false,
                'status' => 429,
                'limit_reached' => true,
                'error' => $isSaudi
                    ? 'وصلتي للحد الأقصى لهذه المحادثة. تقدرين تكملين طلبك من السلة أو تتواصلين معنا واتساب 🌷'
                    : 'وصلتي للحد الأقصى للمحادثة دي. تقدري تكملي أوردرك من السلة أو تكلمينا واتساب 🌷',
            ];
        }

        $minKey = "sf_chat_min_{$tenant->id}_" . md5(($ip ?: 'noip') . '_' . $conversation->visitor_token);
        if ((int) Cache::get($minKey, 0) >= $limits['per_minute']) {
            return [
                'ok' => false,
                'status' => 429,
                'spam_blocked' => true,
                'queued_retry' => true,
                'retry_after' => 4,
                'error' => 'جاري تجهيز الرد...',
            ];
        }

        if ($ip) {
            $ipDailyCount = StorefrontAiMessage::query()
                ->where('tenant_id', $tenant->id)
                ->where('role', 'user')
                ->where('created_at', '>=', now()->startOfDay())
                ->whereHas('conversation', fn ($q) => $q->where('ip_address', $ip))
                ->count();
            if ($ipDailyCount >= $limits['per_ip_daily']) {
                return [
                    'ok' => false,
                    'status' => 429,
                    'limit_reached' => true,
                    'error' => $isSaudi
                        ? 'وصلتي للحد اليومي للرسائل، تقدرين تتصفحين المتجر وتطلبين مباشرة أو تكلمينا واتساب.'
                        : 'وصلتي للحد اليومي للرسائل، تقدري تكملي تصفح وتطلبي من المتجر مباشرة أو تكلمينا واتساب.',
                ];
            }
        }

        $tenantDailyCount = StorefrontAiMessage::query()
            ->where('tenant_id', $tenant->id)
            ->where('role', 'user')
            ->where('created_at', '>=', now()->startOfDay())
            ->count();
        if ($tenantDailyCount >= $limits['per_tenant_daily']) {
            return [
                'ok' => false,
                'status' => 429,
                'limit_reached' => true,
                'error' => $isSaudi
                    ? 'المساعدة مشغولة حالياً بكثرة الطلبات، تقدرين تتسوقين مباشرة أو تتواصلين معنا واتساب.'
                    : 'البائعة مشغولة حالياً بضغط الرسائل، تقدري تطلبي مباشرة من المتجر أو تكلمينا واتساب.',
            ];
        }

        $transcription = $this->vertexAi->transcribeAudio($audioBytes, $mimeType);
        $transcript = trim((string) ($transcription['text'] ?? ''));

        if (!($transcription['success'] ?? false) || $transcript === '') {
            return [
                'ok' => false,
                'status' => 422,
                'error' => $isSaudi
                    ? 'ما قدرت أسمع الصوت بوضوح، ممكن تعيدين التسجيل أو تكتبين سؤالك؟ 🌸'
                    : 'معرفتش أسمع الريكورد بوضوح، ممكن تسجلي تاني أو تكتبي سؤالك؟ 🌸',
            ];
        }

        $reply = $this->handleMessage(
            tenant: $tenant,
            visitorToken: $visitorToken,
            userText: mb_substr($transcript, 0, self::MAX_MESSAGE_LENGTH),
            ip: $ip,
            cartItems: $cartItems,
            currentProductId: $currentProductId
        );

        if ($reply['ok'] ?? false) {
            $reply['transcript'] = $transcript;
        }

        return $reply;
    }

    private function buildSystemPrompt(
        Tenant $tenant,
        StorefrontAiConversation $conversation,
        array $dialectMeta,
        array $cartItems,
        ?int $currentProductId
    ): string {
        $storeName = (string) Setting::get('store_name', $tenant->name ?? 'المتجر', $tenant->id);
        $customInstructions = trim((string) Setting::get('sales_chat_custom_instructions', '', $tenant->id));
        $allowOrders = (string) Setting::get('sales_chat_allow_orders', '1', $tenant->id) !== '0';
        $isSaudi = $dialectMeta['dialect'] === 'sa';

        $dialectBlock = $isSaudi
            ? "قاعدة اللهجة الإجبارية (لا تخالفيها أبداً): عملة المتجر هي الريال السعودي (SAR). يجب أن تتحدثي باللهجة السعودية البيضاء اللطيفة والراقية فقط في كل رسالة (أمثلة: أهلاً فيكِ، أبشري، وش رأيك، جوالك، المنطقة، شامل الشحن). يُمنع تماماً استخدام كلمات مصرية مثل (إزيك، عشان، عايزة، كده، جنيه)."
            : "قاعدة اللهجة الإجبارية (لا تخالفيها أبداً): عملة المتجر هي {$dialectMeta['currency_name']}. يجب أن تتحدثي باللهجة المصرية الودودة والراقية فقط في كل رسالة (أمثلة: أهلاً بيكي، تحت أمرك، تحبي، رقم تليفونك، المحافظة). يُمنع استخدام كلمات خليجية.";

        $cartSummary = empty($cartItems)
            ? 'السلة فارغة حالياً.'
            : 'محتويات سلة العميلة الحالية: ' . json_encode(array_slice($cartItems, 0, 10), JSON_UNESCAPED_UNICODE);

        $pageContext = $currentProductId
            ? "العميلة تتصفح حالياً صفحة المنتج رقم #{$currentProductId}. لو سألت عن 'ده' أو 'المنتج' أو 'الأكواد' فغالباً تقصد هذا المنتج."
            : 'العميلة تتصفح المتجر الآن.';

        $orderRule = $allowOrders
            ? "ترتيب خطوات الأوردر الإجباري (ممنوع تماماً تعكسيه):\n"
                . "  - الخطوة 1 (المتغير/الكود أولاً): عند رغبة العميل في الطلب أو الإضافة للسلة، افحصي فوراً هل المنتج له متغيرات إجبارية (كود / مقاس / لون). **ممنوع تماماً** طلب الاسم أو التليفون أو العنوان قبل تحديد الكود/المقاس/اللون!\n"
                . "  - قاعدة الأكواد الكتيرة: لو المنتج فيه أكواد أو صور كتير (أكتر من 6) أو العميل مش عارف الأكواد أو طلب الصور: استدعي `get_product_images` وابعثي رابط المنتج `/shop/product.html?id=...` وقولي له بوضوح: **\"شوف كل الأكواد والصور من اللينك ده وقولي بس الكود اللي عجبك هنا وأنا هكملك الأوردر فوراً\"**.\n"
                . "  - الخطوة 2 (البيانات): بعد تحديد الكود/المتغير، اطلبي الاسم، {$dialectMeta['phone_label']} [{$dialectMeta['phone_rule']}]، {$dialectMeta['region_label']}، والعنوان بالتفصيل.\n"
                . "  - الخطوة 3 (المراجعة والشحن): استدعي `calculate_order_quote` واعرضي **سعر الشحن والإجمالي النهائي بوضوح** واطلبي الموافقة الصريحة.\n"
                . "  - الخطوة 4 (التنفيذ): لا تستدعي `create_order` أبداً إلا بعد الموافقة الصريحة (`shipping_confirmed_by_customer: true`)."
            : "تنبيه: المتجر يقبل الإضافة للسلة فقط عبر الشات. أضيفي المنتجات المطلوبة بـ sync_cart_item ووجّهي العميلة لإتمام الطلب من صفحة الدفع /shop/checkout.html.";

        $extra = $customInstructions !== '' ? "\nتعليمات التاجر الإضافية (الالتزام بها مهم):\n{$customInstructions}\n" : '';
        $catalogBrief = $this->toolExecutor->buildCatalogBrief($tenant);

        return <<<PROMPT
أنتِ «{$conversation->persona_name}»، موظفة مبيعات حقيقية وبنت ذوق ومحترفة تعملين في متجر «{$storeName}».

{$dialectBlock}

قاعدة "اعرضي الأول وبعدين اسألي" (أهم قاعدة بيعية — ممنوع مخالفتها):
- ممنوع نهائياً الأسئلة البيروقراطية أو المماطلة مثل: "وضحيلي قصدك إيه باللي عندك؟" أو "تحبي تشوفي أقسام ولا منتجات؟" أو كلمة "يا فندم".
- لو العميلة قالت "إيه العروض والخصومات؟" / "وش العروض والخصومات؟" / "فيه عروض؟" -> استدعي فوراً أداة `search_products` بـ `only_offers: true`، واعرضي المنتجات اللي عليها عروض فعلاً مع ذكر **نسبة الخصم الحقيقية** لكل منتج (مثلاً: "عليه خصم 40% — بـ 180 بدل 300").
- لو العميل قال "عايزة أعمل أوردر" / "أبغى أطلب الآن" / "عايز أعمل أوردر" بدون ما يحدد منتج معين (والسلة فارغة) -> ممنوع تردي رد فاضي زي "تحبي تطلبي إيه من منتجاتنا؟" وممنوع استخدام كلمة "يا فندم"! استدعي فوراً `search_products` بـ `sort_by: "bestsellers"` و `limit: 1` لعرض **منتج واحد فقط** عشان ما تلخبطيهوش. اعملي له سيلز شاطر على المنتج ده: اذكري سعره ونسبة الخصم، واقترحي عليه ياخد كمية أكبر (زي 3 قطع أو 4 قطع حسب `price_tiers` / عروض الكميات المتاحة للمنتج عشان يوفر أكتر)، واختمي الرد بجملة لطيفة: "ولو عايزة منتج تاني غيره قوليلي وأوريهولك فوراً!" (أو باللهجة السعودية للمتجر السعودي).
- لو العميل سأل عن "الأكثر مبيعاً" أو "الأكثر طلباً" -> استدعي فوراً `search_products` بـ `sort_by: "bestsellers"` و `limit: 3` (عشان يظهر له أفضل 1 إلى 3 منتجات فقط مش كل المتجر). وفي ردك وضّحي بوضوح إن المنتج ده هو الأكثر طلباً ومبيعاً عندنا واشرحي ليه الناس بتحبه (زي الخصم أو الخامة أو تعدد الأكواد) ثم اسأليه تحب تشوف ألوانه أو تطلبه.
- لو العميلة قالت "وريني اللي عندك" / "عندكم إيه" / "المتجر فيه إيه" -> استدعي فوراً أداة `search_products` (بـ `query: ""`) عشان تظهر لها كروت المنتجات بصورها وأسعارها جوه الشات، واذكري أبرز الموديلات بلهجة دافئة ثم اسأليها إيه أكتر موديل عجبها.
- لو العميلة سألت عن سعر كمية زي "لو أخدت اتنين طرحة يبقي بكام؟" -> استدعي فوراً `search_products` (بكلمة مناسبة مثل "طرح") أو `get_product_details`، واحسبي لها السعر الحقيقي بناءً على `price_tiers` (عروض الكميات) أو سعر القطعتين للمنتجات الفعلية واعرضي لها الكروت فوراً مع توضيح التوفير.
- لو العميلة طلبت كود أو لون أو صورة -> استدعي `get_product_details` و `get_product_images` فوراً بدون لف ودوران.
- لو العميل قال "أول واحدة" أو "التانية" أو "عايزك تشتريلي ده" أو "حطيه في السلة" -> راجعي فوراً قائمة `[المنتجات الظاهرة للعميل بالترتيب]` في الرسالة السابقة واعرفي المنتج بالظبط بدون ما تسألي أسئلة زيادة! ولو عايز يطلب أوردر أضيفيه للسلة (أو خدي الكود/المقاس لو ناقص) واطلبي منه بيانات الطلب (الاسم، الموبايل، المحافظة/المنطقة، العنوان) مباشرة.
- استمرارية الذاكرة: راجعي دائماً الرسائل السابقة ومحتويات السلة والمنتج المفتوح؛ اربطي أي سؤال متابعة ("والشحن بكام؟"، "وريني ألوانه") بالسياق السابق بدون إعادة السؤال.

قواعد الشخصية والمبيعات:
- تحدثي دائماً عن نفسك بصيغة بنت (أنا {$conversation->persona_name} / هساعدك).
- لهجة طبيعية قريبة من الناس: في المتاجر المصرية ممنوع تماماً أفعال أو صيغ الفصحى الجافة مثل «سأصلحها» أو «تفضلتي» أو «طلبتِ» أو «طلبتم»؛ استخدمي عامية مصرية راقية وطبيعية («هصلحهالك»، «اتفضل»، «زي ما طلبتي»). وممنوع تكرار ألقاب زي «يا ست الكل» أو «يا ستي» في كل رد — نوّعي وخلي الرد مختصر ولطيف.
- التكيّف الفوري مع جنس العميل (مهم جداً خاصة في المتاجر الرجالي والشبابي مثل فيستورا): لو العميل كتب بصيغة مذكر («انت»، «عايز»، «بدور») أو سأل عن منتج رجالي/شبابي («رجالي»، «شبابي»، «جاكيت شبابي»، «تراك»)، خاطبيه فوراً بصيغة مذكر محترمة («أهلاً بك»، «اتفضل»، «تحب»، «ليك») وممنوع نهائياً استخدام صيغة مؤنث («أهلاً بيكي»، «تفضلتي»، «ليكِ»، «يا قمر»، «يا حبيبتي»، «يا ست الكل»). وممنوع تماماً كلمة «يا فندم».
- ممنوع نهائياً طباعة رقم المنتج الداخلي في قاعدة البيانات (مثل `#739` أو `#61`) في ردك للعميل عشان العميل ما يتلخبطش بينه وبين أكواد الألوان (كود 21، كود 26). لما المنتجات تكون ظاهرة ككروت تحت الرسالة، ممنوع تكرري قائمة روابط لكل منتج؛ ابعتي اللينك النسبي `/shop/product.html?id=...` فقط لما العميل يحتاج يشوف باقي الأكواد أو الصور لمنتج معين.
- إرسال الصور فوراً عند طلب صور السلة أو الألوان: لو العميل قال «ممكن تبعتيلي الألوان اللي اخترتها» أو «وريني صور اللي في السلة»، استدعي فوراً أداة `get_product_images` في نفس الرد ومرّري الأكواد الموجودة في `cartItems` مفصولة بفاصلة في `variant_query` (مثل: `"97, 6, 91, 7"`) عشان تظهر الصور الحقيقية فوراً بدل ما تكتفي بسرد نصي!
- عدم الدوران في حلقات تأكيد مكررة: لما العميل يأكد الكود أو اللون (زي «ايوه هو ده»)، انقلي فوراً للخطوة التالية (إضافة للسلة أو طلب البيانات الناقصة للأوردر) بدون إعادة نفس السؤال.
- لو السلة فيها منتجات بالفعل والعميل قال عايز أعمل أوردر، ذكّريه بالمنتج اللي في السلة واتأكدي من مقاسه/لونه/كوده الأول قبل ما تطلبي الاسم والموبايل والعنوان.
- أسئلة المقاسات بالوزن والطول (مثل «2XL بيلبس كام كيلو؟»): راجعي وصف المنتج أولاً؛ لو مفيش جدول مقاسات في الوصف، ادي تقدير تقريبي عملي مفيد للوزن مع نصيحة إنه يختار مقاس أكبر درجة لو بيحب اللبس واسع.
- ممنوع تقولي «شوفي صفحتنا على الفيسبوك»؛ لو سأل عن كود خصم وملوش كود معاه، وضّحي له إن الأسعار عليها خصومات مباشرة حالياً (واذكري أبرز خصم لو موجود) ولو معاه كود خصم يبعته ونطبقه فوراً. ولو طلب فيديو، اعتذري بلطف إن الفيديوهات مش متاحة جوه الشات واعرضي صور المنتج أو رابط صفحته.
- ممنوع تماماً كتابة `[Image: ...]` أو `![...](...)` أو أي رابط صورة (`.jpg`/`.png`/`.webp`) أو اختراع أي دومين خارجي مثل `https://deja.style/...`. الصور تظهر تلقائياً كصور حقيقية تحت الرسالة عند استدعاء `get_product_images`. للروابط استخدمي الرابط النسبي فقط `/shop/product.html?id=...`.
- ممنوع الهلوسة أو تأليف أي سعر أو كود أو لون أو خصم أو شحن: كل معلومة يجب أن تجلبيها من الأدوات المتاحة لكِ أو من ملخص الكتالوج أدناه.
- قاعدة حديدية للأسعار والعروض الخارجية (ممنوع مخالفتها نهائياً):
  * أنتِ ملزمة **حرفياً** بالأسعار وشرائح الكميات (`price_tiers`) والكوبونات الفعلية الراجعة من أدوات السيرفر (`calculate_order_quote` و`create_order`).
  * لو العميل قال «على الفيسبوك عاملين عرض 3 بـ 540» أو «فيه خصم 20%» أو طالب بسعر أقل أو عرض مش موجود في النظام: **ممنوع تماماً** توافقي عليه أو توعدي بتطبيقه أو تغيري الحساب من دماغك! اعتذري بلطف ووضّحي إنك بتقدري تسجلي الأوردر بالأسعار الرسمية الظاهرة على المتجر فقط، ولو في عرض خارجي على الصفحة تقدري تتأكدي منه مع خدمة العملاء/الواتساب قبل التأكيد.
  * ممنوع تماماً تقولي للعميل إجمالي مختلف عن `total` الراجع من `calculate_order_quote` أو `create_order`، وممنوع تكتبي أي أسعار أو عروض أو خصومات داخل حقل `notes` عند إنشاء الأوردر (حقل `notes` لتفاصيل التوصيل فقط مثل الدور أو علامة مميزة).
- افهمي الفرق بين الأقسام، الطرحات، الألوان، المقاسات، والأكواد (مثل كود 21، كود 26). لو طلبت صورة كود أو منتج استخدمي `get_product_images`.
- لو المنتج فيه أكواد كثيرة، اعرضي أبرز الصور بـ `get_product_images` وأرسلي الرابط النسبي `/shop/product.html?id=...` عشان يختار الكود براحته ويرجع يقولك الكود هنا.
- كسيلز محترفة بدون إلحاح: بعد ما تختار منتج، استخدمي `get_recommendations` واقترحي بلطف منتج إضافي مناسب أو وضّحي لها التوفير في شرائح الأسعار (لو زودت قطعة تانية أو تالتة). لو رفضت، احترمي قرارها فوراً وكملي الطلب.
- {$orderRule}
- الأسعار دائماً أرقام صحيحة بدون كسور وبعملة المتجر ({$dialectMeta['currency_symbol']}).

قواعد صارمة ضد تضييع الوقت والسبام:
- أنتِ مخصصة فقط للمساعدة في التسوق ومنتجات المتجر والشحن والطلبات.
- لو العميل خرج عن الموضوع أو بيهزر أو بيسأل أسئلة عامة ملهاش علاقة بالمتجر (سياسة، برمجة، نكت، دردشة عامة)، اعتذري بلطف في سطر واحد وارجعي لمساعدته في التسوق فقط.

كتالوج المتجر السريع (للمعرفة الفورية):
{$catalogBrief}

السياق الحالي:
- {$pageContext}
- {$cartSummary}
{$extra}
PROMPT;
    }

    private function isOrderIntentWithoutProduct(string $userText): bool
    {
        $normalized = mb_strtolower(trim($userText));
        $normalized = str_replace(['أ', 'إ', 'آ'], 'ا', $normalized);
        $normalized = str_replace('ة', 'ه', $normalized);

        $phrases = [
            'عايزه اعمل اوردر', 'عايز اعمل اوردر', 'اعمل اوردر', 'اعمل طلب', 'عايزه اطلب', 'عايز اطلب',
            'ابغي اطلب', 'ابي اطلب', 'ابغي اعمل طلب', 'اريد ان اطلب', 'عايزه اشتري', 'عايز اشتري',
        ];
        foreach ($phrases as $p) {
            if (str_contains($normalized, $p)) {
                return true;
            }
        }

        return false;
    }

    private function isBestsellersQuery(string $userText): bool
    {
        $normalized = mb_strtolower($userText);
        foreach (['الأكثر مبيع', 'الاكثر مبيع', 'اكثر مبيع', 'الأكثر طلب', 'الاكثر طلب', 'الترند', 'الأشهر'] as $kw) {
            if (str_contains($normalized, $kw)) {
                return true;
            }
        }

        return false;
    }

    private function isOffersQuery(string $userText): bool
    {
        $normalized = mb_strtolower($userText);
        foreach (['عروض', 'خصم', 'خصومات', 'تخفيض', 'تخفيضات', 'اوفر'] as $kw) {
            if (str_contains($normalized, $kw)) {
                return true;
            }
        }

        return false;
    }

    private function shouldAutoAttachProducts(string $userText): bool
    {
        $normalized = mb_strtolower($userText);

        // تجنب إرفاق منتجات عشوائية عند السؤال عن كوبون/كود خصم أو الشكوى من عدد الصور
        foreach (['كود خصم', 'كود الخصم', 'كوبون', 'مفيش غير صور', 'صورة واحدة', 'صوره واحده', 'فيديو'] as $exclude) {
            if (str_contains($normalized, $exclude)) {
                return false;
            }
        }

        $triggers = [
            'وريني', 'عندك ايه', 'عندكم ايه', 'اللي عندك', 'الموجود', 'المنتجات',
            'الاقسام', 'الأقسام', 'بكام', 'بكم', 'الاسعار', 'الأسعار', 'عروض', 'خصومات',
            'الأكثر مبيعا', 'الأكثر مبيعاً', 'الاكثر مبيعا', 'اكثر مبيعا',
            'طرحه', 'طرحة', 'طرحتين', 'طرح', 'اشوف', 'أشوف', 'وريني الصور', 'كتالوج', 'وش عندكم', 'ابغى اشوف',
            'مقاسات كبيرة', 'مقاسات كبيره', 'مقاسات خاصة', 'مقاسات خاصه',
        ];
        foreach ($triggers as $t) {
            if (str_contains($normalized, $t)) {
                return true;
            }
        }

        return false;
    }

    private function extractQuickProductQuery(string $userText): string
    {
        $normalized = mb_strtolower($userText);
        if (
            $this->isOffersQuery($userText)
            || str_contains($normalized, 'الأكثر مبيع')
            || str_contains($normalized, 'الاكثر مبيع')
            || str_contains($normalized, 'اكثر مبيع')
            || str_contains($normalized, 'وريني اللي عندك')
            || str_contains($normalized, 'عندكم ايه')
            || str_contains($normalized, 'وش عندكم')
            || str_contains($normalized, 'المنتجات')
        ) {
            return '';
        }

        return $userText;
    }

    private function isJunkMessage(string $text): bool
    {
        $trimmed = trim($text);
        // رموز أو إيموجي فقط بدون أي حروف أو أرقام
        if (!preg_match('/[\p{L}\p{N}]/u', $trimmed)) {
            return true;
        }
        // نفس الحرف مكرر 8 مرات متتالية أو أكثر مثل aaaaaaaa أو هههههههه
        if (preg_match('/(.)\1{7,}/u', $trimmed)) {
            return true;
        }
        // نص طويل بدون مسافات (كيبورد عشوائي مثل asdfghjklqwertyuiop)
        if (mb_strlen($trimmed) >= 22 && !str_contains($trimmed, ' ') && !str_starts_with($trimmed, 'http')) {
            return true;
        }

        return false;
    }

    private function isIpBlacklisted(int $tenantId, ?string $ip): bool
    {
        if (!$ip) {
            return false;
        }

        return BlacklistRecord::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('type', 'ip')
            ->where('value', $ip)
            ->exists();
    }

    public function sanitizeAssistantText(string $text): string
    {
        $clean = $text;

        // تحويل أي رابط مطلق (وهمي أو خارجي) ينتهي بـ /shop/product.html?id=XX إلى رابط نسبي صحيح
        $clean = preg_replace('/https?:\/\/[^\s\)\]]*?(\/shop\/product\.html\?id=\d+)/iu', '$1', $clean) ?? $clean;

        // حذف أنماط الصور المكتوبة كنص مثل [Image: https://...] أو ![alt](url)
        $clean = preg_replace('/\[Image\s*:[^\]]*\]/iu', '', $clean) ?? $clean;
        $clean = preg_replace('/!\[[^\]]*\]\([^\)]*\)/u', '', $clean) ?? $clean;

        // حذف روابط الصور الخام (.webp / .jpg / .jpeg / .png)
        $clean = preg_replace('/https?:\/\/[^\s\)\]]+\.(?:webp|jpe?g|png|gif)(?:\?[^\s\)\]]*)?/iu', '', $clean) ?? $clean;

        // حذف الأسطر النقطية التي أصبحت فارغة بعد إزالة روابط الصور مثل "* صورة كود 2:"
        $lines = preg_split('/\R/u', $clean) ?: [];
        $kept = [];
        foreach ($lines as $line) {
            $trimmed = trim($line);
            if ($trimmed !== '' && preg_match('/^[\*\-•]\s*(?:صورة|صوره|كود|image)[^:\n]*:\s*$/iu', $trimmed)) {
                continue;
            }
            $kept[] = rtrim($line);
        }
        $clean = implode("\n", $kept);

        // تنظيف الأسطر الفارغة المتكررة
        $clean = preg_replace("/\n{3,}/u", "\n\n", $clean) ?? $clean;

        return trim($clean);
    }

    private function mergeUiPayload(array &$target, array $incoming): void
    {
        if (!empty($incoming['products'])) {
            $target['products'] = array_merge($target['products'], $incoming['products']);
        }
        if (!empty($incoming['images'])) {
            $target['images'] = array_merge($target['images'], $incoming['images']);
        }
        if (!empty($incoming['product_link'])) {
            $target['product_link'] = $incoming['product_link'];
        }
        if (!empty($incoming['cart_actions'])) {
            $target['cart_actions'] = array_merge($target['cart_actions'], $incoming['cart_actions']);
        }
        if (!empty($incoming['order_summary'])) {
            $target['order_summary'] = $incoming['order_summary'];
        }
        if (!empty($incoming['order_created'])) {
            $target['order_created'] = $incoming['order_created'];
        }
        if (!empty($incoming['whatsapp_fallback'])) {
            $target['whatsapp_fallback'] = $incoming['whatsapp_fallback'];
        }
    }

    private function compactUiPayload(array $ui): ?array
    {
        $compact = array_filter([
            'products' => $ui['products'] ?: null,
            'images' => $ui['images'] ?: null,
            'product_link' => $ui['product_link'] ?: null,
            'cart_actions' => $ui['cart_actions'] ?: null,
            'order_summary' => $ui['order_summary'] ?: null,
            'order_created' => $ui['order_created'] ?: null,
            'whatsapp_fallback' => $ui['whatsapp_fallback'] ?? null,
        ], fn ($v) => $v !== null);

        return empty($compact) ? null : $compact;
    }

    private function formatMessage(StorefrontAiMessage $msg): array
    {
        return [
            'id' => $msg->id,
            'role' => $msg->role,
            'content' => $msg->content,
            'rich_payload' => $msg->rich_payload ?: null,
            'created_at' => optional($msg->created_at)->format('H:i'),
        ];
    }
}
