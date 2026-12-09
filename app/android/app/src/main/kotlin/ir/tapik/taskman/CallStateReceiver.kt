package ir.tapik.taskman

import android.content.BroadcastReceiver
import android.content.Context
import android.content.Intent
import android.telephony.TelephonyManager

/** Watches call state; when a call that was answered/placed ends, shows the "call notes" notification. */
class CallStateReceiver : BroadcastReceiver() {
    override fun onReceive(context: Context, intent: Intent) {
        if (intent.action != TelephonyManager.ACTION_PHONE_STATE_CHANGED) return
        if (!CallNotes.enabled(context)) return
        val state = intent.getStringExtra(TelephonyManager.EXTRA_STATE) ?: return
        val p = context.getSharedPreferences("taskman_call_state", Context.MODE_PRIVATE)
        @Suppress("DEPRECATION")
        val number = intent.getStringExtra(TelephonyManager.EXTRA_INCOMING_NUMBER)
        when (state) {
            TelephonyManager.EXTRA_STATE_OFFHOOK -> {
                p.edit().putBoolean("inCall", true).apply()
                if (!number.isNullOrBlank()) p.edit().putString("number", number).apply()
            }
            TelephonyManager.EXTRA_STATE_RINGING -> {
                if (!number.isNullOrBlank()) p.edit().putString("number", number).apply()
            }
            TelephonyManager.EXTRA_STATE_IDLE -> {
                // Broadcast is delivered twice on some devices (with and without number) — handle once.
                if (p.getBoolean("inCall", false)) {
                    val n = p.getString("number", null)
                    p.edit().putBoolean("inCall", false).remove("number").apply()
                    CallNotes.show(context, n)
                } else {
                    p.edit().remove("number").apply()
                }
            }
        }
    }
}
