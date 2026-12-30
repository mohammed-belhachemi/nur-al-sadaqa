# نور الصدقة — Nur al-Sadaqa

تطبيق قرآن وصلاة وأذكار مجاني، بلا إعلانات، صدقة جارية بإذن الله.
العربية أولاً، ثم الإنجليزية والفرنسية. يعمل دون إنترنت بعد التثبيت،
والحساب اختياري للمزامنة فقط.

🌐 https://nuralsadaqa.com ·
Instagram / TikTok: [@nur.alsadaqa](https://instagram.com/nur.alsadaqa) ·
X / Telegram / YouTube: @nuralsadaqa


## ماذا يفعل؟

- المصحف كاملاً دون إنترنت (نص عثماني من Tanzil، دون أي تعديل)
- مواقيت الصلاة والقبلة محسوبة على الجهاز، وتنبيهات أذان محلية
- أذكار، حفظ ومراجعة، علامات مرجعية، بطاقات مشاركة
- وضع ضيف كامل: كل شيء يعمل دون حساب. الحساب اختياري فقط لمزامنة
  تقدّمك بين أجهزتك

## هل يتجسّس؟

لا. هذا القسم مكتوب ليُفحص، لا ليُصدَّق: كل ادعاء فيه يمكن التحقق منه
في هذا المستودع.

- **لا ميكروفون، لا كاميرا، لا جهات اتصال، لا رسائل.** هذه الأذونات
  غير موجودة في التطبيق أصلاً، فالتسجيل مستحيل تقنياً لا ممنوعاً فقط.
- **تنبيه الصلاة منبّه محلي** (AlarmManager + إشعار) يعمل دون إنترنت،
  ولا يسجّل صوتاً ولا يرسل شيئاً.
- **لا إعلانات، لا أدوات تتبّع، لا تحليلات.** لا Firebase ولا Google
  Analytics ولا AdMob ولا أي SDK طرف ثالث. الدليل: قائمة الاعتماديات
  الكاملة أدناه — `react` و`react-dom` فقط في الواجهة، وثلاثة ملفات
  Java في غلاف أندرويد، وPHP صريح في الخادم. لا تشفير/تعمية للكود.
- **الاتصال الوحيد** هو `nuralsadaqa.com` (انظر الجدول). لا خطوط CDN،
  لا خوادم خارجية تلقائياً. الروابط الخارجية (خرائط، مشاركة) تُفتح
  فقط عند ضغطك عليها.
- **الموقع اختياري**، عند الضغط فقط، وبدقة تقريبية (مدينة) تكفي
  لمواقيت الصلاة والقبلة، والحساب على الجهاز. لا تتبّع في الخلفية.

### الأذونات ولماذا؟

| الإذن | لماذا | متى |
|---|---|---|
| `INTERNET` / `ACCESS_NETWORK_STATE` | تسجيل الدخول ومزامنة التقدّم (اختياري) | عند الاستخدام |
| `ACCESS_COARSE_LOCATION` | مواقيت الصلاة والقبلة لمدينتك | عند الضغط فقط، بموافقتك |
| `POST_NOTIFICATIONS` | تنبيه دخول وقت الصلاة | بموافقتك (أندرويد 13+) |
| `SCHEDULE_EXACT_ALARM` | تنبيه في الوقت الدقيق لا بعده | من إعدادات النظام |
| `RECEIVE_BOOT_COMPLETED` | إعادة ضبط منبّهات الصلاة بعد إعادة التشغيل | عند الإقلاع |
| `VIBRATE` | اهتزاز مع التنبيه إن فعّلته | مع التنبيه |
| `SET_WALLPAPER` | تعيين خلفية من داخل التطبيق بطلبك | عند الضغط فقط |
| `WRITE_EXTERNAL_STORAGE` (أندرويد 9 فأقل فقط) | حفظ صورة بطاقة على الأجهزة القديمة | عند الحفظ فقط |

غير موجودة عمداً: الميكروفون، الكاميرا، جهات الاتصال، الرسائل،
الموقع في الخلفية، قراءة المعرض. `allowBackup=false` وحركة المرور
غير المشفّرة معطّلة.

### الشبكة: أين يتصل التطبيق؟

| الوجهة | الغرض | متى |
|---|---|---|
| `https://nuralsadaqa.com/api/auth.php` | تسجيل الدخول / إنشاء حساب (اختياري) | عند تسجيل الدخول |
| `https://nuralsadaqa.com/api/progress.php` | مزامنة التقدّم | إن سجّلت الدخول |
| `https://nuralsadaqa.com/api/stats.php` / `version.php` | عدّاد تنزيلات مجمّع / فحص إصدار (صفحة الموقع) | عند فتح الموقع |

لا وجهة أخرى تلقائياً. روابط المشاركة والخرائط تُفتح في متصفحك عند
الضغط فقط، وتخضع لسياسات تلك الخدمات.

### ماذا يُخزَّن؟

| البيانات | أين | ملاحظة |
|---|---|---|
| تقدّمك وإعداداتك (ضيف) | جهازك فقط | لا يغادر الهاتف |
| البريد + الاسم الاختياري | خادم nuralsadaqa.com (Strato، ألمانيا) | كلمة المرور Argon2id، لا تُخزَّن صريحة |
| التقدّم المزامَن | الخادم | علامات، عدّادات، إعدادات، مدينة مختارة بإحداثيات على مستوى المدينة |
| رموز الجلسة/التحقق | الخادم | مجزّأة (hashed) مع بصمة IP مجزّأة، لا IP صريح في كود التطبيق |

حذف الحساب من داخل التطبيق/الموقع يجهّل البريد والاسم ويحذف التقدّم
والرموز. التفاصيل: [PRIVACY.md](PRIVACY.md).

### الاعتماديات (الدليل)

```json
"dependencies": { "react": "^18.3.1", "react-dom": "^18.3.1" },
"devDependencies": { "@vitejs/plugin-react": "^4.3.1", "vite": "^5.4.0" }
```

هذا كل شيء في الواجهة. غلاف أندرويد: `MainActivity` و`PrayerReceiver`
و`BootReceiver` فقط، بلا مكتبات خارجية وبلا كود أصلي (`.so`).
الخادم PHP صريح بلا أطر تتبّع.

## لقطات شاشة

<!-- TODO(owner): أضف لقطات حقيقية من هاتفك: الرئيسية، المصحف،
     شاشة أذونات أندرويد للتطبيق، وضع الضيف. ضعها في docs/screenshots/
     واربطها هنا. لا تستخدم صوراً مولّدة. -->

_لقطات الشاشة ستُضاف هنا قبل الإطلاق._

## البناء من المصدر

المتطلبات: Node.js LTS، JDK 17، Android SDK (build-tools 34.0.0،
platform android-34). لا Gradle — البناء بـ `aapt2 → javac → d8 →
zipalign → apksigner`.

```bash
cd app
npm ci            # من package-lock.json — لا تستخدم npm install
npm run build
npm test
cd ../android
./build-apk.sh    # APK غير موقّع/تطويري؛ التوقيع الرسمي بمفتاح المالك فقط
```

التفاصيل وقابلية إعادة البناء: [docs/REPRODUCIBLE-BUILD.md](docs/REPRODUCIBLE-BUILD.md)

## شاركه

> نور الصدقة — تطبيق قرآن وصلاة وأذكار مجاني بلا إعلانات، صدقة جارية. شاركه تؤجر بإذن الله. https://nuralsadaqa.com

## الترخيص

الكود: AGPL-3.0-or-later — من يشغّل نسخة معدّلة كخدمة يجب أن ينشر
مصدرها، فلا نسخ مغلقة مليئة بالإعلانات. النص القرآني والخطوط والصور
والاسم/الشعار لها شروطها في [NOTICE](NOTICE). ملخص لا يغني عن النص
الكامل في `LICENSE`.

## المساهمة والأمان

[CONTRIBUTING.md](CONTRIBUTING.md) · ثغرة أمنية؟ لا تفتح issue عاماً —
[SECURITY.md](SECURITY.md)

إعداد وتطوير: بلهاشمي محمد عبد النور

---

# Nur al-Sadaqa (English)

A free, no-ads Quran, prayer-times and adhkar app — sadaqah jariyah,
Arabic first (then English and French). Fully offline after install;
an account is optional and only for syncing your progress.

🌐 https://nuralsadaqa.com · Instagram/TikTok @nur.alsadaqa ·
X/Telegram/YouTube @nuralsadaqa

**Does it spy?** No — and this README is written to be checked, not
believed. No microphone, camera, contacts or SMS permission exists in
the app at all, so recording is technically impossible. The prayer
alert is a local alarm that works offline. No ads, trackers, analytics
or third-party SDKs: the entire frontend dependency list is `react` +
`react-dom`, the Android shell is three Java files, the server is plain
PHP, and nothing is obfuscated. The only host the app contacts is
`nuralsadaqa.com` (auth + progress sync, optional; see the Arabic tables
above — they are the canonical version). Location is opt-in, on tap
only, coarse (city-level) for prayer times/Qibla computed on-device,
with no background tracking. Guest mode is complete: everything works
without an account.

**Build:** Node LTS, JDK 17, Android SDK build-tools 34. `cd app &&
npm ci && npm run build && npm test`, then `cd ../android &&
./build-apk.sh`. See [docs/REPRODUCIBLE-BUILD.md](docs/REPRODUCIBLE-BUILD.md).

**Licence:** code AGPL-3.0-or-later; Quran text, fonts, images and the
name/logo are covered separately in [NOTICE](NOTICE).

Share: «نور الصدقة — تطبيق قرآن وصلاة وأذكار مجاني بلا إعلانات، صدقة جارية. شاركه تؤجر بإذن الله.» https://nuralsadaqa.com

Prepared and developed by: بلهاشمي محمد عبد النور

---

# Nur al-Sadaqa (Français)

Application gratuite et sans publicité : Coran, horaires de prière et
adhkar — sadaqah jariyah, en arabe d'abord, puis anglais et français.
Fonctionne hors ligne ; le compte est facultatif (synchronisation
uniquement). Aucun micro, caméra, contacts, publicité ni traqueur :
seul `nuralsadaqa.com` est contacté, et la localisation approximative
est facultative, au toucher uniquement. Code sous AGPL-3.0-or-later,
voir [NOTICE](NOTICE). https://nuralsadaqa.com

Préparation et développement : بلهاشمي محمد عبد النور
