<?php

namespace App\Http\Controllers\Merchant;

use App\Http\Controllers\Controller;
use App\Models\AiActionLog;
use App\Models\AiMessage;
use App\Models\Tenant;
use App\Services\Ai\QolGazarService;
use App\Services\ImageCompressionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

class AiAssistantController extends Controller
{
    public function __construct(
        private readonly QolGazarService $qolGazarService
    ) {}

    /**
     * Resolve the current tenant and ensure the authenticated user belongs to it
     * (or is a Super Admin in impersonation mode).
     */
    protected function resolveAuthorizedTenant(Request $request): Tenant
    {
        $user = $request->user();
        if (!$user) {
            abort(403);
        }

        try {
            $tenant = app(Tenant::class);
        } catch (\Throwable $e) {
            abort(403);
        }

        if (!$tenant || !$tenant->id) {
            abort(403);
        }

        $isMember = (int) $user->tenant_id === (int) $tenant->id;
        $isOwner = $user->ownedTenants()->where('id', $tenant->id)->exists();
        $isPivotMember = $user->tenants()->where('tenants.id', $tenant->id)->exists();
        $isSuperAdmin = $user->isSuperAdmin();

        if (!$isSuperAdmin && !$isMember && !$isOwner && !$isPivotMember) {
            abort(403, 'ليس لديك صلاحية استخدام قول جزر في هذا المتجر. تأكد من تسجيل الدخول بحساب هذا المتجر.');
        }

        return $tenant;
    }

    public function state(Request $request): JsonResponse
    {
        $tenant = $this->resolveAuthorizedTenant($request);

        try {
            return response()->json(
                $this->qolGazarService->getActiveState($tenant, $request->user())
            );
        } catch (\Illuminate\Validation\ValidationException|\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            throw $e;
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => 'تعذر تحميل حالة قول جزر حالياً، حاول مرة أخرى.',
            ], 500);
        }
    }

    public function sendMessage(Request $request): JsonResponse
    {
        $tenant = $this->resolveAuthorizedTenant($request);
        $user = $request->user();

        $validated = $request->validate([
            'message'         => 'required_without_all:audio,images|nullable|string|max:2000',
            'audio'           => 'required_without_all:message,images|nullable|file|max:8192',
            'images'          => 'required_without_all:message,audio|nullable|array|max:10',
            'images.*'        => 'image|max:5120',
            'conversation_id' => 'nullable|integer',
            'current_path'    => 'nullable|string|max:255',
        ]);

        try {
            $rateKey = "qolgazar:msg:{$tenant->id}:{$user->id}";
            if (RateLimiter::tooManyAttempts($rateKey, 12)) {
                $seconds = RateLimiter::availableIn($rateKey);

                return response()->json([
                    'message' => "تم إرسال رسائل كثيرة بسرعة، برجاء الانتظار {$seconds} ثانية.",
                    'code'    => 'rate_limited',
                ], 429);
            }
            RateLimiter::hit($rateKey, 60);

            $conversationId = isset($validated['conversation_id']) ? (int) $validated['conversation_id'] : null;
            $currentPath = $validated['current_path'] ?? null;

            $attachments = [];
            if ($request->hasFile('images')) {
                foreach ($request->file('images') as $index => $imageFile) {
                    if ($imageFile && $imageFile->isValid()) {
                        $storedPath = ImageCompressionService::compressAndStore(
                            $imageFile,
                            "ai-uploads/{$tenant->id}",
                            'public'
                        );
                        $attachments[] = [
                            'index' => $index + 1,
                            'path'  => $storedPath,
                            'url'   => asset('storage/' . $storedPath),
                            'name'  => $imageFile->getClientOriginalName(),
                        ];
                    }
                }
            }

            if ($request->hasFile('audio')) {
                $audioFile = $request->file('audio');
                $ext = strtolower((string) $audioFile->getClientOriginalExtension());
                $mime = strtolower((string) ($audioFile->getClientMimeType() ?: $audioFile->getMimeType() ?: 'audio/webm'));
                $allowedExts = ['webm', 'ogg', 'mp4', 'm4a', 'mp3', 'wav', 'mpeg', 'aac'];

                if (!str_starts_with($mime, 'audio/') && !str_starts_with($mime, 'video/webm') && !in_array($ext, $allowedExts, true)) {
                    return response()->json([
                        'message' => 'صيغة الملف الصوتي غير مدعومة.',
                    ], 422);
                }

                if (str_starts_with($mime, 'video/webm')) {
                    $mime = 'audio/webm';
                }

                $audioBytes = file_get_contents($audioFile->getRealPath());
                if ($audioBytes === false || $audioBytes === '') {
                    return response()->json([
                        'message' => 'تعذر قراءة الملف الصوتي، حاول التسجيل مرة أخرى.',
                    ], 422);
                }

                $result = $this->qolGazarService->handleUserAudioMessage(
                    $tenant,
                    $user,
                    $audioBytes,
                    $mime,
                    $conversationId,
                    $currentPath,
                    $attachments
                );

                if (!empty($result['transcription_failed'])) {
                    return response()->json([
                        'code'    => 'transcription_failed',
                        'message' => $result['error'] ?? 'مقدرتش أسمع الصوت بوضوح، ممكن تسجل الفويس تاني أو تكتب سؤالك؟',
                    ], 422);
                }
            } else {
                $textMsg = trim((string) ($validated['message'] ?? ''));
                if ($textMsg === '' && !empty($attachments)) {
                    $count = count($attachments);
                    $textMsg = $count === 1 ? 'رفعت صورة جديدة' : "رفعت {$count} صور";
                }

                $result = $this->qolGazarService->handleUserMessage(
                    $tenant,
                    $user,
                    $textMsg,
                    $conversationId,
                    $currentPath,
                    $attachments
                );
            }

            if (!empty($result['ai_failed'])) {
                return response()->json([
                    'code'    => 'ai_unavailable',
                    'message' => $result['error'] ?? 'في ضغط لحظي على قول جزر دلوقتي؛ جرب تبعت رسالتك تاني بعد لحظات.',
                    'limits'  => $result['limits'] ?? null,
                ], 503);
            }

            if (!empty($result['limit_reached'])) {
                $limitType = $result['limit_type'] ?? 'daily';
                if ($limitType === 'conversation') {
                    return response()->json(array_merge($result, [
                        'code'    => 'conversation_limit_reached',
                        'message' => $result['error'] ?? 'تم الوصول إلى الحد الأقصى لرسائل هذه المحادثة.',
                    ]), 422);
                }

                return response()->json(array_merge($result, [
                    'code'    => 'daily_limit_reached',
                    'message' => $result['error'] ?? 'تم الوصول إلى الحد اليومي للرسائل.',
                ]), 429);
            }

            return response()->json([
                'version'           => $result['version'] ?? \App\Services\Ai\QolGazarService::VERSION,
                'conversation_id'   => $result['conversation_id'] ?? ($result['conversation']['id'] ?? null),
                'conversation'      => $result['conversation'] ?? null,
                'user_message'      => $result['user_message'] ?? null,
                'assistant_message' => $result['assistant_message'] ?? null,
                'action_logs'       => $result['action_logs'] ?? [],
                'superseded_action_ids' => $result['superseded_action_ids'] ?? [],
                'limits'            => $result['limits'] ?? null,
            ]);
        } catch (\Illuminate\Validation\ValidationException|\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            throw $e;
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'code'    => 'ai_unavailable',
                'message' => 'في ضغط لحظي على قول جزر دلوقتي؛ جرب تبعت رسالتك تاني بعد لحظات.',
            ], 500);
        }
    }

    public function newConversation(Request $request): JsonResponse
    {
        $tenant = $this->resolveAuthorizedTenant($request);

        try {
            return response()->json(
                $this->qolGazarService->startNewConversation($tenant, $request->user())
            );
        } catch (\Illuminate\Validation\ValidationException|\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            throw $e;
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => 'تعذر بدء محادثة جديدة حالياً، حاول مرة أخرى.',
            ], 500);
        }
    }

    public function confirmAction(Request $request, AiActionLog $actionLog): JsonResponse
    {
        $tenant = $this->resolveAuthorizedTenant($request);

        if ((int) $actionLog->tenant_id !== (int) $tenant->id) {
            abort(403);
        }

        try {
            return response()->json(
                $this->qolGazarService->confirmAction($tenant, $request->user(), $actionLog)
            );
        } catch (\Throwable $e) {
            $msg = $e->getMessage();
            $isArabic = preg_match('/[\x{0600}-\x{06FF}]/u', $msg) === 1;

            return response()->json([
                'success' => false,
                'message' => $isArabic ? $msg : 'تعذر تنفيذ الإجراء حالياً، يرجى المحاولة مرة أخرى.',
            ], 422);
        }
    }

    public function cancelAction(Request $request, AiActionLog $actionLog): JsonResponse
    {
        $tenant = $this->resolveAuthorizedTenant($request);

        if ((int) $actionLog->tenant_id !== (int) $tenant->id) {
            abort(403);
        }

        try {
            return response()->json(
                $this->qolGazarService->cancelAction($tenant, $request->user(), $actionLog)
            );
        } catch (\Throwable $e) {
            $msg = $e->getMessage();
            $isArabic = preg_match('/[\x{0600}-\x{06FF}]/u', $msg) === 1;

            return response()->json([
                'success' => false,
                'message' => $isArabic ? $msg : 'تعذر إلغاء الإجراء حالياً.',
            ], 422);
        }
    }

    public function rateMessage(Request $request, AiMessage $aiMessage): JsonResponse
    {
        $tenant = $this->resolveAuthorizedTenant($request);

        if ((int) $aiMessage->tenant_id !== (int) $tenant->id) {
            abort(403);
        }

        $validated = $request->validate([
            'rating' => 'nullable|in:helpful,not_helpful',
        ]);

        try {
            $updated = $this->qolGazarService->rateMessage(
                $tenant,
                $request->user(),
                $aiMessage,
                $validated['rating'] ?? null
            );

            return response()->json([
                'message' => $updated,
                'rating'  => $updated->rating,
            ]);
        } catch (\Illuminate\Validation\ValidationException|\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            throw $e;
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => 'تعذر حفظ التقييم حالياً.',
            ], 500);
        }
    }
}
