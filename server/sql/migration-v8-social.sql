-- Nur al-Sadaqa v8 addendum: social media manager + follow announcement.
-- Run once on installs that already imported migration-v8.sql (the same
-- seeds are also appended to migration-v8.sql and schema.sql for fresh /
-- not-yet-upgraded installs). Idempotent: existing owner values are
-- NEVER overwritten. Back up the database first.
--
-- SAFETY: every platform seeds INACTIVE. The intended @nuralsadaqa handle
-- is pre-filled for the owner in Admin -> Social, but api/config.php only
-- publishes a link after the owner claims/verifies the account and flips
-- its toggle. WhatsApp seeds empty (no guessed number/channel).

SET NAMES utf8mb4;

INSERT INTO settings (setting_key, setting_value) VALUES
  ('social_links', '{"instagram":{"handle":"@nuralsadaqa","url":"https://www.instagram.com/nuralsadaqa/","active":false},"tiktok":{"handle":"@nuralsadaqa","url":"https://www.tiktok.com/@nuralsadaqa","active":false},"youtube":{"handle":"@nuralsadaqa","url":"https://www.youtube.com/@nuralsadaqa","active":false},"telegram":{"handle":"@nuralsadaqa","url":"https://t.me/nuralsadaqa","active":false},"facebook":{"handle":"@nuralsadaqa","url":"https://www.facebook.com/nuralsadaqa","active":false},"x":{"handle":"@nuralsadaqa","url":"https://x.com/nuralsadaqa","active":false},"whatsapp":{"handle":"","url":"","active":false}}'),
  ('follow_announcement', '{"active":false,"text":{"ar":"تابعنا على منصاتنا الرسمية ليصلك جديد نور الصدقة 🌿","en":"Follow our official accounts for Nur al-Sadaqa updates 🌿","fr":"Suivez nos comptes officiels pour les nouveautés de Nur al-Sadaqa 🌿"},"updated_at":0}')
ON DUPLICATE KEY UPDATE setting_key = setting_key;
