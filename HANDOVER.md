# ملف تسليم المشروع — منصة أوردر سيف (OrderSaif Handover)
> **تاريخ التحديث:** 25 ديسمبر 2026  
> **الإصدار:** الإنتاج الحي (Live Production)  
> **الموقع الرسمي:** [https://ordersaif.com](https://ordersaif.com)

---

## 1. نظرة عامة على المشروع (Project Overview)
**OrderSaif** هي منصة برمجية سحابية مصرية بنظام (SaaS Multi-Tenant) مخصصة لإنشاء وإدارة المتاجر الإلكترونية وصفحات الهبوط (Landing Pages) في مصر والوطن العربي بدون أي عمولة على المبيعات (0% عمولة).

* كل تاجر يسجل على المنصة يحصل تلقائياً على متجر منفصل على نطاق فرعي (Subdomain) خاص به (مثل `store.ordersaif.com`)، مع إمكانية ربط نطاق مخصص خاص به (Custom Domain).
* المنصة مجهزة بأدوات تسويق متقدمة (ربط بيكسل فيسبوك، تيك توك، سناب شات)، نظام تأكيد الطلبات التلقائي عبر الواتساب (Auto-Confirm)، ربط بوابات الشحن الإلكتروني (J&T, Bosta, Aramex)، وأدوات لمكافحة الأوردرات الوهمية والسبام.

---

## 2. البنية التقنية (Tech Stack)

| المكون | التقنية المستخدمة | التفاصيل |
|---|---|---|
| **Backend** | Laravel 12 (PHP 8.2+) | معمارية Multi-Tenancy عبر Host Headers والـ Middleware |
| **Frontend (لوحات التحكم)** | Inertia.js + React (JSX) + Tailwind CSS | لوحة السوبر أدمن + لوحة تحكم التاجر |
| **Frontend (واجهة المتاجر)** | Pure HTML5 + Vanilla JS + Tailwind | 5 ثيمات خفيفة فائقة السرعة مع ملف موحد `shared.js` |
| **قاعدة البيانات** | MySQL 8 | قاعدة بيانات موحدة مع عزل المستأجرين عبر `tenant_id` مفهرس |
| **خادم الإنتاج (Server)** | خادم سحابي يعمل بـ OpenLiteSpeed | تشغيل PHP عبر `lsphp`، ويدعم التخزين المؤقت عالي الأداء |
| **إدارة النشر (CI/CD)** | GitHub Actions + SSH | رفع فوري بدون توقف (Zero-Downtime Deployment) |

---

## 3. خريطة الروابط والدومينات (Domain Routing Architecture)

النظام مقسم معمارياً لثلاثة محاور عبر ملف [`routes/web.php`](file:///e:/programing/flutter%20project/ordersaif.com/routes/web.php):

| الاستخدام | الرابط في بيئة الإنتاج | الرابط في بيئة التطوير المحلية |
|---|---|---|
| **المنصة الرئيسية واللاندنج** | `https://ordersaif.com` | `http://OrderSaif.localhost:8000` |
| **تسجيل تاجر جديد** | `https://ordersaif.com/register` | `http://OrderSaif.localhost:8000/register` |
| **لوحة تحكم السوبر أدمن** | `https://app.ordersaif.com/dashboard` | `http://app.OrderSaif.localhost:8000/dashboard` |
| **مراقبة المساعد الذكي (قول جزر)** | `https://app.ordersaif.com/ai-assistant` | `http://app.OrderSaif.localhost:8000/ai-assistant` |
| **دخول السوبر أدمن** | `https://app.ordersaif.com/login` | `http://app.OrderSaif.localhost:8000/login` |
| **واجهة متجر التاجر** | `https://{slug}.ordersaif.com` | `http://{slug}.OrderSaif.localhost:8000` |
| **لوحة تحكم التاجر** | `https://{slug}.ordersaif.com/admin/dashboard` | `http://{slug}.OrderSaif.localhost:8000/admin/dashboard` |
| **دخول التاجر** | `https://{slug}.ordersaif.com/admin/login` | `http://{slug}.OrderSaif.localhost:8000/admin/login` |

### صفحات السياسات المعتمدة قانونياً لبوابات الدفع (Paymob):
* **سياسة الاسترجاع والإلغاء:** `https://ordersaif.com/refund-policy` (مع تحويل تلقائي من `/refund` و `/return-policy`).
* **الشروط والأحكام:** `https://ordersaif.com/terms`
* **سياسة الخصوصية وأمان البيانات:** `https://ordersaif.com/privacy`
* **اتفاقية مستوى الخدمة:** `https://ordersaif.com/sla`
* **مركز المساعدة والدعم:** `https://ordersaif.com/help` و `https://ordersaif.com/contact`

---

## 4. نظام الباقات والمحفظة المالية (Subscriptions & Wallet)

### أ. الباقات المتاحة:
1. **الباقة التجريبية الافتتاحية (Free Trial):**
   * يحصل التاجر فور التسجيل على **100 ج.م رصيد هدية مجانية** في محفظته لمعاينة واستقبال أول 50 أوردر مجاناً.
   * ميزة التأكيد التلقائي بالواتساب (Auto-Confirm) مفعلة فوراً للخصم من رصيد الهدية الافتتاحي (1 ج.م للرسالة).
2. **باقة الدفع لكل أوردر (2 ج.م / أوردر):**
   * بدون اشتراك شهري ثابت؛ يشحن التاجر محفظته بأي مبلغ، ويتم خصم **2 ج.م فقط** عند فتح ومعاينة كل أوردر جديد يصل للمتجر.
3. **الاشتراك الشهري الشامل (4,000 ج.م شهرياً):**
   * فتح وإدارة غير محدودة لكافة الأوردرات والمنتجات بدون خصم 2 ج على الأوردر، مع خصم 1 ج لرسائل الواتساب التلقائي من المحفظة.

### ب. شحن المحفظة (Wallet Top-up):
* **شحن يدوي (Manual):** تحويل عبر فودافون كاش أو إنستاباي ورفع صورة إشعار التحويل لمراجعته وتفعيله يدوياً من السوبر أدمن.
* **شحن فوري إلكتروني (Instant Paymob):** دفع لحظي بالبطاقات البنكية (فيزا، ماستركارد، ميزة) والمحافظ الإلكترونية؛ يضاف الرصيد لحظياً وموثقاً في سجل المعاملات عبر [`PaymobService.php`](file:///e:/programing/flutter%20project/ordersaif.com/app/Services/PaymobService.php).
* **إقرار الشروط:** تم تفعيل خانة إقرار إجباري (Click-to-accept) قبل إتمام الدفع الفوري بالمحفظة للتأكيد على الشروط وسياسة الاسترجاع.

### ج. سياسة الاسترجاع والإلغاء (Refund Rules):
* مبالغ شحن المحفظة والاشتراكات خدمات رقمية فورية غير قابلة للاسترجاع النقدي بمجرد إضافتها.
* **الضمان:** المتجر يظل شغالاً مع العميل، والرصيد يظل متاحاً في المحفظة بدون تاريخ انتهاء صلاحية ويُستخدم حسب الباقة المختارة.
* **الاستثناءات التقنية:** الخصم المكرر أو الخصم دون وصول الرصيد خلال 24 ساعة يُرد لنفس وسيلة الدفع الأصلية (Paymob) خلال 7 إلى 14 يوم عمل.

---

## 5. مزايا النظام المتقدمة (Key Features & Modules)

### 1. مكافحة الأوردرات الوهمية والسبام (Anti-Fraud & Duplicate Detection):
* **كشف الطلبات المكررة:** فحص فوري وذكي في قائمة الطلبات وتفاصيل الطلب يعرض شارة تحذيرية تفاعلية `🔁 مكرر (X)` عند تكرار رقم هاتف العميل، مع إمكانية الفلترة السريعة بنقرة واحدة.
* **تتبع عنوان الـ IP والدولة:** تسجيل تلقائي لـ Real IP الحقيقي ودولة العميل حتى خلف Cloudflare أو البروكسي (`Order::creating`).
* **قائمة الحظر المعزولة لكل تاجر (Tenant-Isolated Blacklist):** إمكانية حظر رقم الهاتف أو حظر عنوان الـ IP والشبكة بالكامل من متجر التاجر بضغطة زر واحدة لمنع الطلبات الفيك (`GhostOrderBlockerMiddleware`).

### 2. الواتساب التلقائي وبوابة Meta Cloud API:
* إرسال رسائل تأكيد فورية للعميل مع أزرار تفاعلية (تأكيد الطلب / إلغاء الطلب).
* **تسجيل وتتبع كافة ردود العميل:** أي رد يكتبه العميل (حتى لو أرسل أكثر من 20 رسالة) يُسجل فوراً في تفاصيل الطلب بالوقت والتاريخ بنظام 12 ساعة بدون ثواني.
* **دعم الوسائط المتعددة بالكامل:** تنزيل وحفظ الصور والملاحظات الصوتية (Voice Notes) والفيديوهات والمستندات تلقائياً من خوادم Meta، مع إمكانية الاستماع للفويس عبر مشغل صوتي مدمج وتكبير وتنزيل الصور مباشرة من لوحة التحكم.

### 3. ثيمات المتجر والمنتجات:
* 5 ثيمات للمتاجر (`starter`, `bold`, `default`, `modern`, والأساسي) بمسار `resources/views/shop/`.
* الأسعار أرقام صحيحة بدون كسور (Integers)، والكميات الافتراضية للتباينات 100، ويمنع الـ `json_encode` اليدوي للـ Arrays في الكنترولرز لوجود `$casts` بموديل [`Product.php`](file:///e:/programing/flutter%20project/ordersaif.com/app/Models/Product.php).
* إلزام اختيار الأكواد والمواصفات المخصصة وحزم الأسعار من داخل صفحة المنتج وتوجيه كروت المتجر الخارجية لها لمنع نزول أي منتج بدون كود.

### 4. دعم السوق السعودي وبوابة الدفع Kashier (تحديث ديسمبر 2026):
* **التخصيص التلقائي حسب الدولة (`country_code`):**
  * عند ضبط المتجر على السعودية (`SA`)، يقوم [`StorefrontController.php`](file:///e:/programing/flutter%20project/ordersaif.com/app/Http/Controllers/StorefrontController.php) وصفحات `product.html` و `checkout.html` في جميع الثيمات الـ 5 تلقائياً بضبط:
    * التحقق من رقم الجوال السعودي (10 أرقام تبدأ بـ `05` مع تطبيع تلقائي للأرقام التي تبدأ بـ `9665` أو `009665` أو `5`).
    * تحويل مسميات "المحافظة" إلى "المنطقة"، وعرض الإجمالي بعملة المتجر الفعلية (`StoreCurrency.format`) بدلاً من النص الثابت.
    * الإبقاء على قواعد متاجر مصر (`EG` — 11 رقماً تبدأ بـ `01`) كما هي دون أي تأثير.
* **بوابة الدفع الإلكتروني Kashier & Apple Pay:**
  * تم تفعيل `apple_pay` ضمن `allowedMethods` (`card,wallet,apple_pay`) في [`KashierService.php`](file:///e:/programing/flutter%20project/ordersaif.com/app/Services/KashierService.php) لكل من جلسات شراء المتاجر وشحن المحفظة (تعمل عبر صفحة دفع كاشير على الويب بدون اشتراك أو شهادات إضافية).
  * إصلاح `KashierService::forGateway()` لقراءة `api_secret` كبديل عند غياب `secret_key`.
  * تجديد مفاتيح Kashier (`Secret Key` و `Payment API Key`) بعد ترحيل كاشير لنظام المفاتيح الجديد في ديسمبر 2026، والتحقق الحي بنجاح (`HTTP 200`) على عملات `EGP` و `USD` و `SAR`، في الإعدادات العامة (شحن المحافظ) ومتجري `deja` (رقم 32) و `deja-saudi` (رقم 58).
* **متجر ديجا سعودي (`deja-saudi` — Tenant #58):**
  * النطاق: `https://deja-saudi.ordersaif.com` | الدولة: `SA` | العملة الأساسية: `SAR` (مع تفعيل `USD`).
  * الباقة: باقة العمولة (`plan_id = 4` — 2 ج.م / أوردر)، مع رصيد محفظة افتتاحي 5,000 ج.م.
  * الشحن: تفعيل مناطق المملكة الـ 13 بسعر شحن موحد **29 ريال** بدون أي محافظات مصرية.
  * الهوية: لوجو مخصص باسم **«ديچا سعودي»** وبانر مستقل، ونقل منتج الطرحة الكابتشينو 3×1 (ID `#788`) بالصور والأكواد الـ 49 ووصف باللهجة السعودية وشرائح الأسعار من 1 إلى 10 قطع.

### 5. المساعد الذكي للتجار «قول جزر 🥕» (Qol Gazar AI Assistant — تحديث 22 ديسمبر 2026):
* **المعمارية والربط مع Google Vertex AI:**
  * الربط المباشر مع نموذج `gemini-2.5-flash` (`thinkingBudget: 0`) عبر [`VertexAiService.php`](file:///e:/programing/flutter%20project/ordersaif.com/app/Services/Ai/VertexAiService.php) بمصادقة RS256 JWT مخزنة مؤقتاً (50 دقيقة) مع Fallback تلقائي متعدد المناطق (`global → us-central1 → europe-west4`)، وتفريغ الصوت (`transcribeAudio`).
  * ملف مفاتيح الخدمة `storage/app/private/google-vertex.json` مستثنى داخل `.gitignore` (لا يُرفع لـ Git أبداً)، ومثبت على خادم الإنتاج في `/home/ordersaif.com/deploy/shared/storage/app/private/google-vertex.json` مع متغيرات `VERTEX_*` داخل `shared/.env`.
* **المحرك والأدوات وقاعدة المعرفة:**
  * [`QolGazarService.php`](file:///e:/programing/flutter%20project/ordersaif.com/app/Services/Ai/QolGazarService.php): حلقة استدعاء أدوات (حتى 5 جولات)، ذاكرة لآخر 16 رسالة، تحليل الصور المرفقة (Vision)، حماية ضد الهلوسة وإعادة المحاولة الصامتة، وإرجاع المعاملة تلقائياً عند فشل الاتصال بالذكاء الاصطناعي دون خصم من حصة التاجر.
  * [`QolGazarToolExecutor.php`](file:///e:/programing/flutter%20project/ordersaif.com/app/Services/Ai/QolGazarToolExecutor.php): نحو 58 أداة معزولة بالكامل بكل متجر (`tenant_id`) تغطي المنتجات والأسعار والتباينات، الطلبات وتقارير المبيعات والإيرادات (`get_sales_and_revenue_report`) وحساب عروض الأسعار (`calculate_order_quote`)، التحديث الجماعي للمنتجات والشحن، التصنيفات والكوبونات والأب سيل، الثيمات واسترجاع الثيم (`revert_store_theme`)، البيكسلات وإعدادات المتجر، قائمة الحظر، وطلب شحن المحفظة (`submit_wallet_deposit`). كافة عمليات التعديل والكتابة تتطلب موافقة التاجر عبر بطاقة تأكيد صريحة (`pending_confirmation`)، مع حظر تام للحذف الجماعي (`bulk_delete`).
  * [`QolGazarKnowledgeBase.php`](file:///e:/programing/flutter%20project/ordersaif.com/app/Services/Ai/QolGazarKnowledgeBase.php): سياق حي لبيانات المتجر، الدولة والعملة (`EG`/`SA` — `EGP`/`SAR`/`USD`)، الباقات، الشروحات المنشورة (`Tutorial::where('is_published', true)`)، وخريطة روابط لوحة التاجر.
* **قاعدة البيانات ونقاط النهاية والأمان:**
  * مايجريشن [`2026_12_22_200000_create_ai_assistant_tables.php`](file:///e:/programing/flutter%20project/ordersaif.com/database/migrations/2026_12_22_200000_create_ai_assistant_tables.php) لثلاثة جداول: `ai_conversations`، `ai_messages` (مع `attachments`)، و`ai_action_logs` وموديلاتها (`AiConversation`, `AiMessage`, `AiActionLog`).
  * 6 نقاط نهاية للتاجر تحت `/admin/ai-assistant/*` عبر [`AiAssistantController.php`](file:///e:/programing/flutter%20project/ordersaif.com/app/Http/Controllers/Merchant/AiAssistantController.php) (حد 12 رسالة/دقيقة، ضغط الصور تلقائياً حتى 10 صور، ورفع رسائل صوتية)، و3 نقاط نهاية للسوبر أدمن تحت `app.ordersaif.com/ai-assistant/*` عبر [`AiAssistantMonitorController.php`](file:///e:/programing/flutter%20project/ordersaif.com/app/Http/Controllers/SuperAdmin/AiAssistantMonitorController.php).
  * تحديث [`SecurityHeaders.php`](file:///e:/programing/flutter%20project/ordersaif.com/app/Http/Middleware/SecurityHeaders.php) للسماح بالمايكروفون لنفس الأصل (`microphone=(self)`) و `media-src 'self' blob: data:` لتسجيل وتشغيل الرسائل الصوتية.
* **واجهة التاجر ولوحة مراقبة السوبر أدمن:**
  * مكوّن [`MerchantAiAssistant.jsx`](file:///e:/programing/flutter%20project/ordersaif.com/resources/js/Components/MerchantAiAssistant.jsx) المدمج في [`MerchantLayout.jsx`](file:///e:/programing/flutter%20project/ordersaif.com/resources/js/Layouts/MerchantLayout.jsx) بأيقونة الجزرة المتحركة `QolGazarAvatar` (حالات `wave`/`idle`/`typing`) وألوان الجزرة الدافئة (برتقالي وأخضر)، ودعم الموبايل (`100dvh`)، وبطاقات التأكيد، وروابط التنقل السريع، وتقييم الردود، وزر دعم الواتساب.
  * صفحة [`SuperAdmin/AiAssistant/Index.jsx`](file:///e:/programing/flutter%20project/ordersaif.com/resources/js/Pages/SuperAdmin/AiAssistant/Index.jsx) («محادثات قول جزر 🥕») في لوحة السوبر أدمن لمراقبة المحادثات والإحصائيات وسجل الإجراءات وضبط الحدود.
* **الاختبارات والنشر الحي:**
  * مجموعة اختبارات شاملة في [`QolGazarAssistantTest.php`](file:///e:/programing/flutter%20project/ordersaif.com/tests/Feature/QolGazarAssistantTest.php) (9 اختبارات / 156 تحققاً — ناجحة بالكامل)، وتم النشر الحي والتحقق من اتصال Vertex AI على الإنتاج (`eslam-vps`، إصدار `20261222175013`).

### 6. البائعة الذكية لمتاجر الزباين (Storefront AI Sales Chat — سارة / سعاد / زينب — تحديث 22 ديسمبر 2026):
* **الهوية والأفاتار والأسماء:**
  * أيقونة شات عائمة صغيرة على واجهة المتاجر وصفحات الهبوط تحتوي على 3 صور أفاتار 3D مضغوطة (~9KB للصورة): [`sara.jpg`](file:///e:/programing/flutter%20project/ordersaif.com/public/images/sales-avatars/sara.jpg)، [`soad.jpg`](file:///e:/programing/flutter%20project/ordersaif.com/public/images/sales-avatars/soad.jpg)، [`zeinab.jpg`](file:///e:/programing/flutter%20project/ordersaif.com/public/images/sales-avatars/zeinab.jpg).
  * تدوير تلقائي لـ 3 أسماء (**سارة / سعاد / زينب**) مع تثبيت الاسم والأفاتار لكل زائر طوال جلسته، وإمكانية تعديل الأسماء من لوحة التاجر.
* **قاعدة اللهجة الإجبارية حسب العملة:**
  * عبر [`StorefrontSalesDialectResolver.php`](file:///e:/programing/flutter%20project/ordersaif.com/app/Services/Ai/StorefrontSalesDialectResolver.php): إذا كانت العملة الأساسية للمتجر **ريال سعودي (`SAR`)** تتحدث **باللهجة السعودية فقط** (وتتحقق من رقم جوال سعودي `05XXXXXXXX` باسم «المنطقة»)، وإذا كانت **جنيه مصري (`EGP`)** تتحدث **باللهجة المصرية فقط** (وتتحقق من رقم موبايل مصري `01XXXXXXXXX` باسم «المحافظة»).
* **طبقات مكافحة السبام وتضييع الوقت (قبل استدعاء Vertex AI):**
  * عبر [`StorefrontSalesAiService.php`](file:///e:/programing/flutter%20project/ordersaif.com/app/Services/Ai/StorefrontSalesAiService.php): رفض الرسائل العشوائية/الحروف المكررة/الرموز فقط/أطول من 500 حرف/تكرار نفس الرسالة 3 مرات، وفحص `BlacklistRecord`، وتطبيق حدود قابلة للتعديل من السوبر أدمن (**6 رسائل/دقيقة** للزائر، **25 رسالة/جلسة**، **40 رسالة/يوم لكل IP**، **300 رسالة/يوم للمتجر**).
* **الأدوات والقدرات (معزولة بـ `tenant_id` لكل متجر):**
  * عبر [`StorefrontSalesToolExecutor.php`](file:///e:/programing/flutter%20project/ordersaif.com/app/Services/Ai/StorefrontSalesToolExecutor.php): استعراض الأقسام، البحث في المنتجات، تفاصيل المنتج الكاملة (`sizes`, `colors`, `custom_variants`, `variants_stock`, `price_tiers`)، إرسال صور المنتج أو صورة الكود المحدد عبر عمود `product_images.variant_label`، اقتراح منتجات إضافية (Upsell/Cross-sell)، الإضافة والتعديل في سلة المتجر الحقيقية (`BirdCart`)، حساب الفاتورة والشحن والكوبون من السيرفر، **تنفيذ الأوردر بعد تأكيد سعر الشحن والإجمالي صراحةً** مع خصم مخزون المتغير ومنع التكرار خلال 60 ثانية وتسجيل `[طلب عبر الشات الذكي - اسم البائعة]` وتفعيل الواتساب التلقائي وCAPI وكاشير، بالإضافة إلى تتبع طلب سابق.
* **قاعدة البيانات والكنترولرز والواجهات:**
  * مايجريشن [`2026_12_22_210000_create_storefront_sales_chat_tables.php`](file:///e:/programing/flutter%20project/ordersaif.com/database/migrations/2026_12_22_210000_create_storefront_sales_chat_tables.php) لجدولي `storefront_ai_conversations` و`storefront_ai_messages` وعمود `variant_label` في `product_images` وموديلات [`StorefrontAiConversation.php`](file:///e:/programing/flutter%20project/ordersaif.com/app/Models/StorefrontAiConversation.php) و[`StorefrontAiMessage.php`](file:///e:/programing/flutter%20project/ordersaif.com/app/Models/StorefrontAiMessage.php).
  * الكنترولرز والمسارات: [`StorefrontSalesChatController.php`](file:///e:/programing/flutter%20project/ordersaif.com/app/Http/Controllers/StorefrontSalesChatController.php) (`/public-api/sales-chat/*`)، [`Merchant/SalesChatController.php`](file:///e:/programing/flutter%20project/ordersaif.com/app/Http/Controllers/Merchant/SalesChatController.php) (`/admin/sales-chat/*`)، [`SuperAdmin/SalesChatMonitorController.php`](file:///e:/programing/flutter%20project/ordersaif.com/app/Http/Controllers/SuperAdmin/SalesChatMonitorController.php) (`app.ordersaif.com/sales-chat/*`).
  * ودجت الواجهة: [`sales-chat.css`](file:///e:/programing/flutter%20project/ordersaif.com/public/shop/sales-chat.css) و[`sales-chat.js`](file:///e:/programing/flutter%20project/ordersaif.com/public/shop/sales-chat.js) محقونة تلقائياً في الثيمات الـ 5 عبر [`StorefrontController.php`](file:///e:/programing/flutter%20project/ordersaif.com/app/Http/Controllers/StorefrontController.php) (ما عدا `order-success.html`) وفي [`landing.blade.php`](file:///e:/programing/flutter%20project/ordersaif.com/resources/views/shop/landing.blade.php).
  * صفحات React/Inertia: [`Merchant/SalesChat/Index.jsx`](file:///e:/programing/flutter%20project/ordersaif.com/resources/js/Pages/Merchant/SalesChat/Index.jsx) («البائعة الذكية 👩‍💼»)، [`SuperAdmin/SalesChat/Index.jsx`](file:///e:/programing/flutter%20project/ordersaif.com/resources/js/Pages/SuperAdmin/SalesChat/Index.jsx) («شات المبيعات الذكي 👩‍💼»)، وحقل `gallery_labels` لربط صور المعرض بالأكواد في [`Edit.jsx`](file:///e:/programing/flutter%20project/ordersaif.com/resources/js/Pages/Merchant/Products/Edit.jsx) و[`ProductController.php`](file:///e:/programing/flutter%20project/ordersaif.com/app/Http/Controllers/Merchant/ProductController.php).
* **الاختبارات والبناء:**
  * [`StorefrontSalesChatTest.php`](file:///e:/programing/flutter%20project/ordersaif.com/tests/Feature/StorefrontSalesChatTest.php): **11/11 اختبارات ناجحة** + نجاح `QolGazarAssistantTest` (9/9 — 156 تحققاً) = **20 اختبار ناجح (223 تحققاً)** + نجاح `npm run build`.
* **إصلاح جذري لتوقف Vertex AI على الإنتاج (25 ديسمبر 2026):**
  * **السبب الحقيقي:** سطر `VITE_APP_NAME="\"` المكسور في `/home/ordersaif.com/deploy/shared/.env` جعل مكتبة `Dotenv` تتوقف عند السطر 69 وتتجاهل سطور `VERTEX_*` الجديدة (`project-452dda96-d2e4-4259-8ca` و`gemini-3.8-flash`)، فكان الكود يرجع للقيمة الافتراضية القديمة `fast-order-505012` المقفول فوترتها.
  * **الإصلاح والتحقق الحي:** تصحيح السطر إلى `VITE_APP_NAME="${APP_NAME}"` مع نسخة احتياطية `shared/.env.bak-20261225` وإعادة بناء `config:cache` ومسح كاش الخطأ والتوكن، والتحقق الحي بنجاح على `gemini-3.8-flash` (رد `شغال` خلال `2021ms` واختبار البائعة الذكية الكامل على متجر `Deja` بنجاح `products_count=5`).
  * **تحصين الكود:** إزالة القيمة الافتراضية القديمة `fast-order-505012` من [`config/services.php`](file:///e:/programing/flutter%20project/ordersaif.com/config/services.php)، وجعل [`VertexAiService.php`](file:///e:/programing/flutter%20project/ordersaif.com/app/Services/Ai/VertexAiService.php) يقرأ `project_id` تلقائياً من `google-vertex.json` عند غياب متغير البيئة، وتعميم رابط الفوترة في [`SuperAdmin/SalesChat/Index.jsx`](file:///e:/programing/flutter%20project/ordersaif.com/resources/js/Pages/SuperAdmin/SalesChat/Index.jsx).
* **تحديث معالجة أعطال Vertex AI + منع المحادثات الفارغة + تحويل واتساب + تحسينات المحادثات الحية (25 ديسمبر 2026):**
  * **كشف أعطال الفوترة فوراً (`VertexAiService`):** إضافة `FATAL_ERROR_CACHE_KEY` و`isFatalBillingOrAuthError()` للتوقف الفوري عند خطأ `403 / Billing Disabled` دون تجربة fallback regions، مع دعم بارامتر `thinkingBudget` وتجاهل أجزاء `thought` من النص، وعرض بانر تحذير أحمر مع رابط تفعيل الفوترة داخل [`SuperAdmin/SalesChat/Index.jsx`](file:///e:/programing/flutter%20project/ordersaif.com/resources/js/Pages/SuperAdmin/SalesChat/Index.jsx).
  * **تراجع نظيف + زرار واتساب بديل:** عند فشل Vertex AI يتم حذف رسالة العميل الفاشلة وعدم خصم حصته وعدم إرفاق منتجات عشوائية، وعرض زرار واتساب مباشر (`whatsapp_fallback`) لو المتجر عنده رقم واتساب في [`StorefrontSalesAiService.php`](file:///e:/programing/flutter%20project/ordersaif.com/app/Services/Ai/StorefrontSalesAiService.php) و[`sales-chat.js`](file:///e:/programing/flutter%20project/ordersaif.com/public/shop/sales-chat.js) و[`sales-chat.css`](file:///e:/programing/flutter%20project/ordersaif.com/public/shop/sales-chat.css).
  * **منع تضخم قاعدة البيانات:** تعديل `getInitState()` لعدم إنشاء صفوف في `storefront_ai_conversations` قبل إرسال أول رسالة حقيقية (تثبيت الشخصية بالكاش ساعتين)، وفلترة المحادثات الفارغة (`message_count > 0`) في لوحتي السوبر أدمن والتاجر.
  * **تحسينات بيعية وبحثية من مراجعة الـ 26 محادثة الحقيقية:** خطاب محايد راقٍ يناسب المتاجر الرجالية والحريمي، مرادفات المقاسات الكبيرة (`3X/4X/5X` و`4XL`) في [`StorefrontSalesToolExecutor.php`](file:///e:/programing/flutter%20project/ordersaif.com/app/Services/Ai/StorefrontSalesToolExecutor.php)، ملاحظة دعم الكوبونات في الكتالوج، عدم خلط رقم المنتج بكود اللون، عدم إرفاق منتجات عند سؤال كود الخصم/الفيديو، رد بيعي تلقائي لو النص رجع فارغاً بعد جلب منتجات، وتحديث الكاش إلى `?v=20261225a`.
* **تحديث تثبيت اسم البائعة (ساعتين) + عرض بيعي لمنتج واحد عند طلب الأوردر (22 ديسمبر 2026):**
  * **تثبيت الشخصية لمدة ساعتين:** في `getOrCreateConversation()` داخل [`StorefrontSalesAiService.php`](file:///e:/programing/flutter%20project/ordersaif.com/app/Services/Ai/StorefrontSalesAiService.php)، تحتفظ البائعة بنفس الاسم والأفاتار للزائر عند عمل Refresh أو Reset طالما لم تمر ساعتان منذ آخر نشاط، وبعد الساعتين تختار شخصية مختلفة. مع تثبيت حفظ `visitor_token` في [`sales-chat.js`](file:///e:/programing/flutter%20project/ordersaif.com/public/shop/sales-chat.js).
  * **عرض بيعي لمنتج واحد عند «عايزة أعمل أوردر»:** إضافة `isOrderIntentWithoutProduct()` وتحديث البرومبت وصمام الأمان وإرفاق `price_tiers` في كارت المنتج داخل [`StorefrontSalesToolExecutor.php`](file:///e:/programing/flutter%20project/ordersaif.com/app/Services/Ai/StorefrontSalesToolExecutor.php) لعرض **منتج واحد فقط** مع اقتراح كميات (3 أو 4 قطع حسب شرائح التوفير) والختام بعبارة «ولو عايزة منتج تاني غيره قوليلي». تحديث الكاش إلى `?v=20261222g`.
  * **الاختبارات:** نجاح **28/28 اختباراً (277 تحققاً)**.
* **تحديث «الأكثر مبيعاً» الحقيقي (أفضل 1-3 منتجات فقط) وشارة «الأكثر طلباً» (22 ديسمبر 2026):**
  * **ترتيب حسب المبيعات الفعلية:** إضافة `getBestSellerStats()` (كاش 10 دقائق على آخر 500 طلب غير ملغي/مرتجع) وخيار `sort_by: "bestsellers"` في `search_products` داخل [`StorefrontSalesToolExecutor.php`](file:///e:/programing/flutter%20project/ordersaif.com/app/Services/Ai/StorefrontSalesToolExecutor.php) لعرض **أفضل 1 إلى 3 منتجات فقط** مع `is_bestseller` و`bestseller_rank` و`sold_units`.
  * **توجيه البائعة والشارة على الكارت:** تحديث صمام الأمان والبرومبت في [`StorefrontSalesAiService.php`](file:///e:/programing/flutter%20project/ordersaif.com/app/Services/Ai/StorefrontSalesAiService.php) لتوضيح سبب شهرة المنتج الأكثر طلباً، وإضافة شارة **`⭐ الأكثر طلباً`** أعلى يسار صورة الكارت في [`sales-chat.js`](file:///e:/programing/flutter%20project/ordersaif.com/public/shop/sales-chat.js) و[`sales-chat.css`](file:///e:/programing/flutter%20project/ordersaif.com/public/shop/sales-chat.css) مع تحديث الكاش إلى `?v=20261222f`.
  * **الاختبارات:** نجاح **26/26 اختباراً (269 تحققاً)**.
* **تحديث أزرار البداية البيعية + فلتر العروض بنسب الخصم + توافق الموبايل (22 ديسمبر 2026):**
  * **أزرار بداية بيعية حقيقية:** استبدال زراير الشحن والأقسام في [`StorefrontSalesDialectResolver.php`](file:///e:/programing/flutter%20project/ordersaif.com/app/Services/Ai/StorefrontSalesDialectResolver.php) بـ 3 أزرار بيعية (**العروض والخصومات / الأكثر مبيعاً / عايزة أعمل أوردر**).
  * **فلتر العروض ونسبة الخصم الحقيقية:** إضافة `only_offers` و`discount_percent` و`on_sale` في `search_products` و`formatProductCard` داخل [`StorefrontSalesToolExecutor.php`](file:///e:/programing/flutter%20project/ordersaif.com/app/Services/Ai/StorefrontSalesToolExecutor.php) مع ترتيب الأعلى خصماً أولاً واكتشاف تلقائي لاستعلامات العروض، وعرض شارة `خصم X%` على كروت المنتجات في [`sales-chat.js`](file:///e:/programing/flutter%20project/ordersaif.com/public/shop/sales-chat.js).
  * **تحسين توافق الموبايل:** إضافة `env(safe-area-inset-top/bottom)` و`font-size: 16px` للمدخل لمنع زووم iOS و`scroll-snap` لكروت المنتجات وتحسين `max-width` للفقاعة الترحيبية في [`sales-chat.css`](file:///e:/programing/flutter%20project/ordersaif.com/public/shop/sales-chat.css) مع تحديث الكاش إلى `?v=20261222e`.
  * **الاختبارات:** نجاح **25/25 اختباراً (257 تحققاً)**.
* **تحديث إصلاح روابط الصور والأكواد وترتيب خطوات الأوردر (22 ديسمبر 2026):**
  * **تنظيف الردود ومنع روابط الصور الخام:** إضافة `sanitizeAssistantText()` في [`StorefrontSalesAiService.php`](file:///e:/programing/flutter%20project/ordersaif.com/app/Services/Ai/StorefrontSalesAiService.php) لحذف أنماط `[Image: ...]` وروابط الصور الخام وتحويل أي دومين وهمي إلى الرابط النسبي الصحيح `/shop/product.html?id=...`، ومنع صمام الأمان من إرفاق منتجات عشوائية بعد نجاح `get_product_images`.
  * **إلزام الكود/المتغير قبل بيانات العميل:** إبراز `[متغيرات إجبارية قبل الطلب]` ورابط المنتج في `buildCatalogBrief()`، وإضافة `required_variants` لكروت المنتجات و`missing_variants` + تحذير في `calculate_order_quote()`، وترتيب خطوات الأوردر في البرومبت (الكود أولاً ← البيانات ← مراجعة الشحن ← التنفيذ).
  * **زرار عرض كل الأكواد وتنسيق الروابط:** إرجاع `product_link` من `get_product_images()` وعرض زرار واضح لفتح صفحة المنتج في تبويب جديد مع عبارة إرشادية داخل [`sales-chat.js`](file:///e:/programing/flutter%20project/ordersaif.com/public/shop/sales-chat.js) و[`sales-chat.css`](file:///e:/programing/flutter%20project/ordersaif.com/public/shop/sales-chat.css)، مع تحديث نسخة الكاش إلى `?v=20261222d`.
  * **الاختبارات:** نجاح **23/23 اختباراً (240 تحققاً)** في `StorefrontSalesChatTest` و`QolGazarAssistantTest`.
* **تحديث الطابور + ثبات Focus + المايك الذكي + إصلاح أخطاء المحادثات الحية (22 ديسمبر 2026):**
  * **إصلاح خطأ المتغيرات (`الكود` / `الأكواد`):** إضافة `normalizeProductOptions()` في [`StorefrontSalesToolExecutor.php`](file:///e:/programing/flutter%20project/ordersaif.com/app/Services/Ai/StorefrontSalesToolExecutor.php) لمطابقة أسماء وقيم المتغيرات المخصصة تلقائياً بالبحث العربي المرن.
  * **ذاكرة ترتيب المنتجات الظاهرة:** حقن قائمة `[المنتجات الظاهرة للعميل بالترتيب]` في تاريخ المحادثة المرسل للذكاء الاصطناعي داخل [`StorefrontSalesAiService.php`](file:///e:/programing/flutter%20project/ordersaif.com/app/Services/Ai/StorefrontSalesAiService.php) لتفهم البائعة فوراً عبارات مثل «أول واحدة» أو «التانية».
  * **نظام الطابور بدل رسالة «على مهلك شوية»:** رفع الحد الافتراضي لـ `per_minute` إلى `15` رسالة/دقيقة مع إرجاع `queued_retry: true` عند الضغط المؤقت لإعادة الإرسال تلقائياً من طابور الواجهة مع نقاط الكتابة `...`.
  * **ثبات مربع الكتابة والمايك الذكي:** فصل بناء هيكل نافذة الشات (`renderWindowShell`) عن تحديث الرسائل (`renderMessages`) لمنع فقدان الـ Focus بعد الضغط على Enter، ودمج زر ذكي واحد (مايك عند فراغ المربع يتحول لسهم إرسال شمال بمجرد الكتابة) داخل [`sales-chat.js`](file:///e:/programing/flutter%20project/ordersaif.com/public/shop/sales-chat.js) مع تحديث الكاش إلى `?v=20261222c`.
* **تحديث السهم لليسار + التسجيل الصوتي + ترقية الذكاء البيعي (22 ديسمبر 2026):**
  * **سهم الإرسال شمال (RTL):** استبدال الرمز القديم بأيقونة SVG واضحة متجهة لليسار داخل [`sales-chat.js`](file:///e:/programing/flutter%20project/ordersaif.com/public/shop/sales-chat.js) مع تحديث رقم نسخة الكاش (`?v=20261222b`) في [`StorefrontController.php`](file:///e:/programing/flutter%20project/ordersaif.com/app/Http/Controllers/StorefrontController.php) و[`landing.blade.php`](file:///e:/programing/flutter%20project/ordersaif.com/resources/views/shop/landing.blade.php).
  * **التسجيل الصوتي (الريكورد):** إضافة زر المايك وشريط التسجيل (حتى 30 ثانية مع إلغاء/إرسال) في [`sales-chat.js`](file:///e:/programing/flutter%20project/ordersaif.com/public/shop/sales-chat.js) و[`sales-chat.css`](file:///e:/programing/flutter%20project/ordersaif.com/public/shop/sales-chat.css)، مع نقطة نهاية `POST /public-api/sales-chat/voice` في [`StorefrontSalesChatController.php`](file:///e:/programing/flutter%20project/ordersaif.com/app/Http/Controllers/StorefrontSalesChatController.php) ودالة `handleVoiceMessage()` في [`StorefrontSalesAiService.php`](file:///e:/programing/flutter%20project/ordersaif.com/app/Services/Ai/StorefrontSalesAiService.php) مع فحص حدود السبام قبل تفريغ الصوت.
  * **ترقية الذكاء البيعي والبحث العربي:** إضافة بحث عربي مرن (تطبيع `أ/إ/آ` و `ة/ه` و `ى/ي` والمثنى والجمع مثل `طرحتين -> طرح`) و Fallback ذكي يرجع أبرز منتجات المتجر، مع حقن ملخص الكتالوج وشرائح الأسعار (`buildCatalogBrief`) مباشرة في برومبت البائعة وقاعدة «اعرضي الأول وبعدين اسألي» وصمام أمان لإرفاق كروت المنتجات تلقائياً.

### 7. إرجاع الطلب لحالة «قيد الانتظار» + الشحن المجاني التلقائي عند مبلغ محدد (تحديث 23 ديسمبر 2026):
* **إرجاع الطلب إلى «قيد الانتظار» (فردي وجماعي):**
  * في صفحة الطلبات [`Merchant/Orders/Index.jsx`](file:///e:/programing/flutter%20project/ordersaif.com/resources/js/Pages/Merchant/Orders/Index.jsx) وتفاصيل الطلب [`Show.jsx`](file:///e:/programing/flutter%20project/ordersaif.com/resources/js/Pages/Merchant/Orders/Show.jsx): إضافة قائمة تغيير الحالة مباشرة لكل طلب فردي (كمبيوتر وموبايل)، وإضافة خيار «قيد الانتظار» في شريط التحديد الجماعي (Multi-Select).
  * في [`Merchant/OrderController.php`](file:///e:/programing/flutter%20project/ordersaif.com/app/Http/Controllers/Merchant/OrderController.php): إضافة `deductOrderStock()` لإعادة خصم المخزون تلقائياً عند إعادة تفعيل طلب كان ملغي أو وهمي، ومنع التكرار عند اختيار نفس الحالة.
* **الشحن المجاني التلقائي عند الوصول لمبلغ معين (معزول لكل متجر):**
  * خدمة موحدة [`FreeShippingService.php`](file:///e:/programing/flutter%20project/ordersaif.com/app/Services/FreeShippingService.php) مع دعم العملات المتعددة (`EGP`/`SAR`/`USD`) وفرض الشرط من السيرفر في `CheckoutController` و`OrderController` و`Api\v1\OrderController` والمساعد الذكي.
  * لوحة التحكم: كارت **«الشحن المجاني التلقائي»** داخل **الإعدادات ← الشحن (`/admin/shipping`)** في [`Merchant/Shipping/Index.jsx`](file:///e:/programing/flutter%20project/ordersaif.com/resources/js/Pages/Merchant/Shipping/Index.jsx) مع معاينة حية لشريط التقدم.
  * واجهة المتجر (كل الثيمات الـ 5): شريط تقدم تفاعلي `window.FreeShippingBar` داخل [`shared.js`](file:///e:/programing/flutter%20project/ordersaif.com/public/shop/shared.js) ومفعّل في `cart.html` و`product.html` و`checkout.html` و`checkout.blade.php` و`landing.blade.php` لتحويل الشحن لمجاني تلقائياً.
* **الاختبارات:** [`OrderPendingStatusAndFreeShippingTest.php`](file:///e:/programing/flutter%20project/ordersaif.com/tests/Feature/OrderPendingStatusAndFreeShippingTest.php) — نجاح **30/30 اختباراً (225 تحققاً)** مع اختبارات الدفع والشحن والشات الذكي.

### 8. ربط الألوان وأي متغير مخصص بالصورة (Variant & Color Image Binding — تحديث 24 ديسمبر 2026):
* **الموديل والتوافق الكامل مع القديم والجديد:**
  * في [`Product.php`](file:///e:/programing/flutter%20project/ordersaif.com/app/Models/Product.php): دعم تخزين الألوان كـ `{ name, image }` ودعم المتغيرات المخصصة (`custom_variants`) كـ `{ name, image }` لكل قيمة عند وجود صور (وإبقاؤها نصوصاً عادية عند عدم وجود صور)، مع الحفاظ على مقارنة `variants_stock` على النصوص فقط.
  * إضافة `extractCustomVariantValueNames()`، `extractCustomVariantImagePaths()`، `normalizeColorsForOutput()`، `normalizeCustomVariantsForOutput()`، و`getColorsAttribute()` / `getCustomVariantsAttribute()` مع دعم `data:image/` في `resolveImageUrl()`.
* **الباك إند ومنع التكرار والحذف الآمن:**
  * في [`Merchant/ProductController.php`](file:///e:/programing/flutter%20project/ordersaif.com/app/Http/Controllers/Merchant/ProductController.php): إضافة نقطة رفع منفصلة `POST /admin/products/upload-color-image` (`merchant.products.upload-color-image`) ودوال `processColorsInput()` و`processCustomVariantsInput()` و`sanitizeVariantImagePath()` لترتيب حفظ الصورة الرئيسية وصور المعرض الجديدة قبل ربط المراجع المؤقتة (`__main__` و`__gallery_N__`) بدون أي رفع مكرر، ومزامنة `main_image_path` و`image_url`، ورفض `blob:`، وتحويل `base64` لملف، وإزالة التكرار بالبصمة (`md5_file`).
  * منع الحذف المباشر للملفات واستبداله بـ `deleteProductFileIfUnreferenced()` الذي يفحص عبر كل المتاجر: `products` (`main_image_path`, `image_url`, `colors`, `custom_variants`)، `product_images`، `categories`، `orders`، `abandoned_carts`، و`order_returns`.
  * دعم صيغ صور الموبايل (`heic, heif, jfif`) حتى 20 ميجا في [`StoreProductRequest.php`](file:///e:/programing/flutter%20project/ordersaif.com/app/Http/Requests/StoreProductRequest.php) و[`UpdateProductRequest.php`](file:///e:/programing/flutter%20project/ordersaif.com/app/Http/Requests/UpdateProductRequest.php)، وإصلاح حفظ `existing_gallery` عند استنساخ المنتج.
  * تحديث `/public-api/products` و`/public-api/products/{id}` في [`routes/web.php`](file:///e:/programing/flutter%20project/ordersaif.com/routes/web.php) لإرجاع `colors` و`custom_variants` بروابط الصور المحلولة مع `color_images` و`variant_images` و`gallery_items`.
* **لوحة تحكم التاجر (`Create.jsx` و`Edit.jsx`):**
  * ضغط الصور في المتصفح (`compressImage` بـ `createImageBitmap` + `fallbackCompress`) قبل الرفع مع إظهار نسبة الرفع (`progress.percentage`).
  * نافذة موحدة لربط صورة بأي **لون** أو **قيمة متغير مخصص** (اختيار من صور المنتج الحالية بدون إعادة رفع، أو رفع صورة مخصوصة، أو إزالة الربط)، وفصل صور المعرض المنسوخة عن الجديدة في `Create.jsx`، وإعادة ترقيم `__gallery_N__` تلقائياً عند حذف صورة معرض قبل الحفظ، وإرسال `colors_json` و`custom_variants` عبر `transform()` لتفادي تقسيم `FormData`.
* **واجهة المتجر (كل الثيمات الـ 5) واللاندنج وتفاصيل الطلب:**
  * تحديث `product.html` في الثيمات الـ 5 (شبكة 4 أعمدة على الموبايل، تبديل بالاتجاهين بين الصورة واللون/المتغير عبر `switchMainProductImage` و`onVariantSwatchSelected` مع `sameImageUrl` و`escapeAttr` وتحديث مؤشر السحب `idx`)، وتحديث [`shared.js`](file:///e:/programing/flutter%20project/ordersaif.com/public/shop/shared.js) (مصغّرات صور الألوان في الإضافة السريعة وتحديث الكاش إلى `?v=20261224_1` في 45 صفحة)، وتحديث [`LandingPageController.php`](file:///e:/programing/flutter%20project/ordersaif.com/app/Http/Controllers/LandingPageController.php) و`landing.blade.php` في الثيمات الـ 5.
  * حفظ `selectedColorImage` و`selectedVariantImage` و`piecesSelections` في **كل** مسارات الطلب (`CheckoutController` و`OrderController` و`checkout.blade.php` و`StoreCheckoutOrderRequest`) وعرضها للتاجر مع تكبير الصورة وعرض مصغّرات كل قطعة في [`Merchant/Orders/Show.jsx`](file:///e:/programing/flutter%20project/ordersaif.com/resources/js/Pages/Merchant/Orders/Show.jsx).
* **توافق الذكاء الاصطناعي والتصدير والـ API v1:**
  * تحديث [`StorefrontSalesToolExecutor.php`](file:///e:/programing/flutter%20project/ordersaif.com/app/Services/Ai/StorefrontSalesToolExecutor.php) (مع إضافة صور الألوان والمتغيرات المربوطة في `collectProductImages` وترقية وسم الصورة المحددة فوق اسم المنتج العام)، و[`QolGazarToolExecutor.php`](file:///e:/programing/flutter%20project/ordersaif.com/app/Services/Ai/QolGazarToolExecutor.php) (الحفاظ على صور الألوان عند التعديل)، و[`ImportExportService.php`](file:///e:/programing/flutter%20project/ordersaif.com/app/Services/ImportExportService.php)، و[`Api/v1/ProductController.php`](file:///e:/programing/flutter%20project/ordersaif.com/app/Http/Controllers/Api/v1/ProductController.php) و[`Api/v1/OrderController.php`](file:///e:/programing/flutter%20project/ordersaif.com/app/Http/Controllers/Api/v1/OrderController.php).
* **الاختبارات والبناء:** [`ProductVariantImageTest.php`](file:///e:/programing/flutter%20project/ordersaif.com/tests/Feature/ProductVariantImageTest.php) — نجاح **42/42 اختباراً (449 تحققاً)** مع `StorefrontSalesChatTest` و`QolGazarAssistantTest` و`OrderPendingStatusAndFreeShippingTest` + نجاح `npm run build` (`24.77s`).

---

## 6. نظام الرفع والتحديث الحي (Zero-Downtime Deployment)

> [!IMPORTANT]
> **قاعدة إلزامية دائمة للتشغيل:** أي تعديلات أو ميزات أو إصلاحات برمجية يتم الانتهاء منها والتحقق من سلامتها (فحص Syntax + الاختبارات + `npm run build`)، **يتم رفعها فوراً وتلقائياً بدون سؤال المستخدم** بنظام **Zero-Downtime Deployment** على السيرفر الحي مباشرة عبر `git push origin main` ليعمل النشر التلقائي (`zero_downtime_deploy.sh` شاملاً `php artisan migrate --force`) بدون أي توقف للمتاجر أو الزوار.

يتم الرفع على السيرفر الحي أوتوماتيكياً بمجرد عمل `git push origin main`:

```
Local Code Push ──> GitHub Actions CI/CD ──> SSH to Server ──> ./zero_downtime_deploy.sh
```

### هيكل مسارات النشر على السيرفر:
* **المسار الأساسي:** `/home/ordersaif.com/deploy`
* **المجلدات:**
  * `releases/`: يحتفظ بآخر 3 إصدارات برمجية مؤرخة زمنياً.
  * `shared/`: الملفات المشتركة الدائمة (ملف `.env` المشترك، ومجلد `storage/` الذي يحتوي على الوسائط والفواتير والصور).
  * `current`: رابط رمزي (Symlink) يشير إلى الإصدار الحالي الشغال.
* **آلية التبديل (Atomic Swap):**
  يتم تنزيل الكود في مجلد Release جديد، وتثبيت الحزم (`composer install --no-dev`)، وبناء الفرونت (`npm run build`)، وتشغيل المايجريشن (`php artisan migrate --force`)، وبناء الكاش (`config`, `route`, `view`, `event`)، ثم تبديل الرابط الرمزي `current` فورياً في لحظة واحدة:
  ```bash
  ln -nfs "$RELEASE_DIR" "$CURRENT_DIR"
  ```
  وإعادة تشغيل الـ PHP عبر `killall -9 lsphp` لتحديث الكود في الذاكرة دون انقطاع الموقع عن أي زائر أو متجر نهائياً.

---

## 7. أوامر التطوير والصيانة المحلية السريعة (Developer Cheatsheet)

### تشغيل المشروع محلياً (Windows):
```bash
# Terminal 1: تشغيل خادم لارافيل
php artisan serve --host=0.0.0.0 --port=8000

# Terminal 2: تجميع ومراقبة ملفات الفرونت إند
npm run dev

# بعد أي تعديل على الـ Routes أو ملفات الـ Config محلياً:
php artisan optimize:clear
```

### فحص سلامة القوالب والروابط قبل الرفع:
```bash
# فحص أخطاء لغة PHP
php -l routes/web.php
php -l app/Http/Controllers/PlatformController.php

# مسح كاش المسارات والتأكد من تسجيلها
php artisan route:clear
php artisan route:list --name=main

# بناء ملفات الإنتاج للفرونت إند للتأكد من خلوها من أخطاء الـ Syntax
npm run build

# تشغيل اختبارات المساعد الذكي (قول جزر)
php artisan test tests/Feature/QolGazarAssistantTest.php
```

---

## 8. بيانات الحسابات الافتراضية والتجريبية (Credentials)

| الحساب | البريد الإلكتروني | كلمة المرور | الدور والصلاحيات |
|---|---|---|---|
| **Super Admin** | `admin@OrderSaif.test` | `password` | إدارة المنصة بالكامل، الاشتراكات، بوابات الدفع والواتساب |
| **Merchant Demo** | `merchant@demo.com` | `password` | حساب تاجر تجريبي لاختبار لوحة تحكم المتجر |

> ⚠️ **ملاحظة أمنية:** لا تشارك مفاتيح الـ API أو أسرار الربط (Paymob Secret Key, Meta WhatsApp Token, GitHub Secrets, Google Vertex AI Service Account `storage/app/private/google-vertex.json`) في مستودعات Git العامة، وحافظ على وجودها داخل لوحة السوبر أدمن وملف `.env` الموجود في مجلد `shared/` بالسيرفر فقط.

---

## 9. المهام والتحسينات المستقبلية المقترحة (Backlog)
- [ ] إضافة مؤشر نسبة التسليم للعميل (Delivery Rate Indicator) في تفاصيل الطلب بناءً على سجل طلبات هاتف العميل السابقة.
- [ ] دعم ربط الحساب البنكي المباشر والمحفظة لاستقبال مستحقات التجار التلقائية.
- [ ] إضافة تصدير بوالص الشحن مجمعة بصيغة PDF لشركات الشحن بضغطة زر واحدة.
- [ ] مراجعة وإصلاح الاختبار الموجود مسبقاً `GhostOrderBlockerTest::test_blocker_is_ignored_when_disabled`.

---

## 10. سجل تحديث خفض تكلفة Vertex AI (25 ديسمبر 2026)
- تحويل الموديل الأساسي إلى **`gemini-3.5-flash-lite`** والاحتياطي إلى **`gemini-3.1-flash-lite`** على نقطة `global` فقط (لتوفير ~78–80% من التكلفة قبل مضاعفة سعر `3.8-flash` يوم 1 يناير 2027).
- نقل تفريغ الفويسات إلى **`Cloud Speech-to-Text API`** وتحليل الصور إلى **`Cloud Vision API`** (تُسحب من الباقة المجانية ورصيد الـ `$300`) مع fallback تلقائي إلى `gemini-3.1-flash-lite` عند أي تعذر.

---

## 11. سجل تحديث شات المبيعات وتقسيم الصفحات وإصلاح عرض السلة (29 ديسمبر 2026)
- **صفحة مراقبة السوبر أدمن (`/sales-chat`):**
  - تحويل جدول المحادثات إلى نظام صفحات (Pagination — 20 محادثة/صفحة) مع بحث بالاسم/الهاتف/IP/رقم الأوردر في [`SalesChatMonitorController.php`](file:///e:/programing/flutter%20project/ordersaif.com/app/Http/Controllers/SuperAdmin/SalesChatMonitorController.php) و[`SuperAdmin/SalesChat/Index.jsx`](file:///e:/programing/flutter%20project/ordersaif.com/resources/js/Pages/SuperAdmin/SalesChat/Index.jsx).
  - إضافة جدول **«توزيع المحادثات حسب المتجر»** يعرض لكل متجر: عدد الشاتات، إجمالي الرسائل الفعلية (عميل + بائعة)، عدد رسائل العميل، المتوسط لكل شات، الأوردرات المقفولة، وآخر شات، مع فلترة فورية بضغطة واحدة.
  - تنسيق الخط العريض `**...**` وإظهار شارات المنتجات والصور والأوردرات داخل نافذة عرض المحادثة.
- **إصلاح شكوى عميلة Deja (عرض محتويات السلة في صفحة المنتج):**
  - السبب الفعلي: ملخص الطلب السريع `#quickCheckoutSummary` كان يعرض سعر المنتج الحالي فقط بدون عرض محتويات `BirdCart` رغم أن النموذج يرسل السلة كاملة عند التأكيد، مما جعل العميلة تظن أن قطعة واحدة فقط أُضيفت وتضيف كل قطعة مرتين.
  - الحل في كل الثيمات الـ 5 (`product.html`): إضافة `#qcCartItemsBox` لعرض كل المنتجات والأكواد/الألوان والكميات مع زر إزالة لكل صنف، ومزامنة الإجمالي والشحن المجاني فوراً عند الإضافة (`handleCartAction`) أو التعديل من الشات (`sales-chat.js?v=20261229a`) أو عبر `storage` event.
- **تطوير البائعة الذكية وتفريغ الصوت:**
  - إزالة `en-US` من `alternativeLanguageCodes` في `Cloud Speech-to-Text` داخل [`VertexAiService.php`](file:///e:/programing/flutter%20project/ordersaif.com/app/Services/Ai/VertexAiService.php) لمنع تحويل العامية المصرية لنص إنجليزي عشوائي، وتحسين توجيه Gemini الاحتياطي.
  - دعم البحث عن صور عدة أكواد مفصولة بفاصلة (`97, 6, 91, 7`) بمطابقة حدود رقمية دقيقة داخل [`StorefrontSalesToolExecutor.php`](file:///e:/programing/flutter%20project/ordersaif.com/app/Services/Ai/StorefrontSalesToolExecutor.php).
  - تحديث تعليمات [`StorefrontSalesAiService.php`](file:///e:/programing/flutter%20project/ordersaif.com/app/Services/Ai/StorefrontSalesAiService.php): لهجة مصرية طبيعية بدون فصحى جافة، تكيف فوري مع المذكر/المؤنث، منع طباعة رقم المنتج الداخلي `#ID`، إرسال صور أكواد السلة فوراً عند طلبها، وعدم تكرار أسئلة التأكيد.
