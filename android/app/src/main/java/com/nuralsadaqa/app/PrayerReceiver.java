package com.nuralsadaqa.app;

import android.app.AlarmManager;
import android.app.Notification;
import android.app.NotificationChannel;
import android.app.NotificationManager;
import android.app.PendingIntent;
import android.content.BroadcastReceiver;
import android.content.Context;
import android.content.Intent;
import android.os.Build;

import org.json.JSONArray;
import org.json.JSONObject;

/** Prayer-time notifications (v16). Alarms are scheduled from JS for the
 *  next 7 days (exact when permitted, inexact fallback), stored in
 *  SharedPreferences so BootReceiver restores them after reboot. */
public class PrayerReceiver extends BroadcastReceiver {
    static final String CHANNEL = "prayer";
    private static final int MAX_ALARMS = 60;
    private static final int BASE_CODE = 7000;

    @Override
    public void onReceive(Context ctx, Intent intent) {
        String title = intent.getStringExtra("title");
        String body = intent.getStringExtra("body");
        int id = intent.getIntExtra("id", 1);
        showNotification(ctx, title == null ? "نور الصدقة" : title,
                body == null ? "" : body, id);
    }

    static void ensureChannel(Context ctx) {
        if (Build.VERSION.SDK_INT >= 26) {
            NotificationManager nm = (NotificationManager)
                    ctx.getSystemService(Context.NOTIFICATION_SERVICE);
            if (nm != null && nm.getNotificationChannel(CHANNEL) == null) {
                NotificationChannel ch = new NotificationChannel(CHANNEL,
                        "تنبيهات الصلاة", NotificationManager.IMPORTANCE_HIGH);
                ch.setDescription("تنبيه عند دخول وقت كل صلاة");
                ch.enableVibration(true);
                nm.createNotificationChannel(ch);
            }
        }
    }

    static void showNotification(Context ctx, String title, String body, int id) {
        ensureChannel(ctx);
        Intent open = new Intent(ctx, MainActivity.class);
        open.setFlags(Intent.FLAG_ACTIVITY_NEW_TASK | Intent.FLAG_ACTIVITY_CLEAR_TOP);
        PendingIntent pi = PendingIntent.getActivity(ctx, id, open,
                PendingIntent.FLAG_UPDATE_CURRENT | PendingIntent.FLAG_IMMUTABLE);
        Notification.Builder b = Build.VERSION.SDK_INT >= 26
                ? new Notification.Builder(ctx, CHANNEL)
                : new Notification.Builder(ctx);
        b.setSmallIcon(android.R.drawable.ic_dialog_info)
                .setContentTitle(title)
                .setContentText(body)
                .setStyle(new Notification.BigTextStyle().bigText(body))
                .setAutoCancel(true)
                .setContentIntent(pi);
        if (Build.VERSION.SDK_INT < 26) {
            b.setPriority(Notification.PRIORITY_HIGH)
                    .setDefaults(Notification.DEFAULT_ALL);
        }
        NotificationManager nm = (NotificationManager)
                ctx.getSystemService(Context.NOTIFICATION_SERVICE);
        if (nm != null) nm.notify(id, b.build());
    }

    private static PendingIntent alarmIntent(Context ctx, int code,
                                             String title, String body) {
        Intent i = new Intent(ctx, PrayerReceiver.class);
        i.putExtra("title", title);
        i.putExtra("body", body);
        i.putExtra("id", code);
        return PendingIntent.getBroadcast(ctx, code, i,
                PendingIntent.FLAG_UPDATE_CURRENT | PendingIntent.FLAG_IMMUTABLE);
    }

    static boolean scheduleAll(Context ctx, String itemsJson) {
        try {
            cancelAll(ctx);
            JSONArray arr = new JSONArray(itemsJson);
            AlarmManager am = (AlarmManager) ctx.getSystemService(Context.ALARM_SERVICE);
            if (am == null) return false;
            boolean exact = Build.VERSION.SDK_INT < 31 || am.canScheduleExactAlarms();
            long now = System.currentTimeMillis();
            int scheduled = 0;
            for (int i = 0; i < arr.length() && scheduled < MAX_ALARMS; i++) {
                JSONObject o = arr.getJSONObject(i);
                long at = o.optLong("at", 0);
                if (at <= now) continue;
                PendingIntent pi = alarmIntent(ctx, BASE_CODE + scheduled,
                        o.optString("title", "نور الصدقة"), o.optString("body", ""));
                if (exact) {
                    am.setExactAndAllowWhileIdle(AlarmManager.RTC_WAKEUP, at, pi);
                } else {
                    am.setAndAllowWhileIdle(AlarmManager.RTC_WAKEUP, at, pi);
                }
                scheduled++;
            }
            return scheduled > 0;
        } catch (Exception e) {
            android.util.Log.e("NurAlSadaqa", "scheduleAll", e);
            return false;
        }
    }

    static void cancelAll(Context ctx) {
        AlarmManager am = (AlarmManager) ctx.getSystemService(Context.ALARM_SERVICE);
        if (am == null) return;
        for (int i = 0; i < MAX_ALARMS; i++) {
            am.cancel(alarmIntent(ctx, BASE_CODE + i, "", ""));
        }
    }
}
