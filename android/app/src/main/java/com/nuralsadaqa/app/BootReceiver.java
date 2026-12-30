package com.nuralsadaqa.app;

import android.content.BroadcastReceiver;
import android.content.Context;
import android.content.Intent;

/** Restores scheduled prayer alarms after reboot (v16). */
public class BootReceiver extends BroadcastReceiver {
    @Override
    public void onReceive(Context ctx, Intent intent) {
        if (intent == null || !Intent.ACTION_BOOT_COMPLETED.equals(intent.getAction())) return;
        String json = ctx.getSharedPreferences("nur", Context.MODE_PRIVATE)
                .getString("prayer_alarms", null);
        if (json != null) PrayerReceiver.scheduleAll(ctx, json);
    }
}
