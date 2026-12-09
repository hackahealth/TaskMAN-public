package ir.tapik.taskman

import android.Manifest
import android.app.NotificationChannel
import android.app.NotificationManager
import android.app.PendingIntent
import android.content.Context
import android.content.Intent
import android.content.pm.PackageManager
import android.os.Build
import androidx.core.app.NotificationCompat
import androidx.core.app.NotificationManagerCompat
import androidx.core.app.RemoteInput
import org.json.JSONArray
import org.json.JSONObject

/** Shared helpers for the "notes after each call" notification. */
object CallNotes {
    const val CHANNEL_ID = "call_notes"
    const val NOTIFICATION_ID = 4711
    const val EXTRA_OPEN = "open_call_notes"
    const val KEY_REPLY = "call_note_reply"
    const val EXTRA_CALL_END = "call_end_at"

    /** Same file the Flutter shared_preferences plugin uses; keys carry the "flutter." prefix. */
    private fun prefs(c: Context) = c.getSharedPreferences("FlutterSharedPreferences", Context.MODE_PRIVATE)

    fun enabled(c: Context): Boolean {
        val p = prefs(c)
        return p.getBoolean("flutter.callsEnabled", false) && p.getBoolean("flutter.callNotesPrompt", true)
    }

    fun show(c: Context, number: String?) {
        val nm = c.getSystemService(Context.NOTIFICATION_SERVICE) as NotificationManager
        if (Build.VERSION.SDK_INT >= 26) {
            nm.createNotificationChannel(
                NotificationChannel(CHANNEL_ID, "توضیحات تماس", NotificationManager.IMPORTANCE_HIGH).apply {
                    description = "بعد از هر تماس توضیحات را می‌پرسد"
                }
            )
        }
        if (Build.VERSION.SDK_INT >= 33 &&
            c.checkSelfPermission(Manifest.permission.POST_NOTIFICATIONS) != PackageManager.PERMISSION_GRANTED
        ) return

        val flags = PendingIntent.FLAG_UPDATE_CURRENT or
            (if (Build.VERSION.SDK_INT >= 31) PendingIntent.FLAG_MUTABLE else 0)
        val endedAt = System.currentTimeMillis()

        val open = Intent(c, MainActivity::class.java).apply {
            putExtra(EXTRA_OPEN, true)
            addFlags(Intent.FLAG_ACTIVITY_NEW_TASK or Intent.FLAG_ACTIVITY_SINGLE_TOP)
        }
        val openPi = PendingIntent.getActivity(c, 1, open, PendingIntent.FLAG_UPDATE_CURRENT or PendingIntent.FLAG_IMMUTABLE)

        val reply = Intent(c, CallNoteReplyReceiver::class.java).putExtra(EXTRA_CALL_END, endedAt)
        val replyPi = PendingIntent.getBroadcast(c, 2, reply, flags)
        val input = RemoteInput.Builder(KEY_REPLY).setLabel("توضیحات تماس…").build()
        val action = NotificationCompat.Action.Builder(android.R.drawable.ic_menu_edit, "نوشتن توضیحات", replyPi)
            .addRemoteInput(input).setAllowGeneratedReplies(false).build()

        val who = if (number.isNullOrBlank()) "آخرین تماس" else number
        val n = NotificationCompat.Builder(c, CHANNEL_ID)
            .setSmallIcon(android.R.drawable.sym_action_call)
            .setContentTitle("توضیحات تماس ($who)")
            .setContentText("چه گفته شد؟ چه کاری باید انجام شود؟")
            .setPriority(NotificationCompat.PRIORITY_HIGH)
            .setCategory(NotificationCompat.CATEGORY_REMINDER)
            .setAutoCancel(true)
            .setContentIntent(openPi)
            .addAction(action)
            .build()
        try {
            NotificationManagerCompat.from(c).notify(NOTIFICATION_ID, n)
        } catch (_: SecurityException) {
        }
    }

    /** Queue a note for the Flutter side (applied to the matching call on next app start/resume). */
    fun saveNote(c: Context, note: String, at: Long) {
        val p = prefs(c)
        val arr = try {
            JSONArray(p.getString("flutter.pendingCallNotes", "[]"))
        } catch (_: Exception) {
            JSONArray()
        }
        arr.put(JSONObject().put("note", note).put("at", at))
        p.edit().putString("flutter.pendingCallNotes", arr.toString()).apply()
    }
}
