# المساهمة — Contributing

جزاك الله خيراً على نيتك. نور الصدقة صدقة جارية: مجاني، بلا إعلانات،
بلا تتبّع — هذه ليست تفضيلات، بل شروط قبول أي مساهمة.

## قواعد لا تُكسر

1. **لا إعلانات، لا تتبّع، لا تحليلات، لا SDK طرف ثالث** دون نقاش
   وموافقة مسبقة في issue. كل اعتماد جديد يحتاج مبرراً.
2. **النص القرآني لا يُعدَّل أبداً** (Tanzil، انظر NOTICE). أي خطأ
   مزعوم في النص يُبلَّغ ولا يُصحَّح يدوياً في الكود.
3. **لا أسرار في الكود**: لا مفاتيح، لا كلمات مرور، لا ملفات إعداد
   حقيقية. استخدم `config.sample.php` / `.env.example`.
4. **الخصوصية أولاً**: أي إذن أندرويد جديد أو وجهة شبكة جديدة يجب
   تبريرها في الـPR وتحديث README/PRIVACY معها.
5. المحتوى الديني يحتاج مصدراً موثوقاً مذكوراً في الـPR.

## كيف تساهم؟

- افتح issue أولاً للتغييرات الكبيرة؛ الإصلاحات الصغيرة PR مباشرة.
- فرع من `main`، رسائل commit واضحة، PR واحد لموضوع واحد.
- شغّل الاختبارات قبل الإرسال:

```bash
cd app && npm ci && npm test
find server -name '*.php' -exec php -l {} \;
```

- اتبع [docs/CODE-STANDARDS.md](docs/CODE-STANDARDS.md): تعليقات تشرح
  «لماذا»، لا تكرر «ماذا».
- املأ قالب الـPR كاملاً، خاصة قسم الخصوصية/الأذونات.

## الترخيص للمساهمات

بإرسالك مساهمة توافق على ترخيصها تحت AGPL-3.0-or-later (الكود) كما
في LICENSE/NOTICE، وأنك تملك حق إرسالها.

## English

Thank you. Non-negotiables: no ads/trackers/analytics/third-party SDKs
without prior issue discussion; Quran text is never edited by hand;
no secrets in code; any new permission or network endpoint must be
justified and documented in README/PRIVACY in the same PR; religious
content needs a cited reliable source. Open an issue first for large
changes, run the tests above, and follow docs/CODE-STANDARDS.md.
Contributions are licensed under AGPL-3.0-or-later.
