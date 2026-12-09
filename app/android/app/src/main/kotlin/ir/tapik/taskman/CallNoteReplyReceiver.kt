package ir.tapik.taskman

import android.content.BroadcastReceiver
import android.content.Context
import android.content.Intent
import androidx.core.app.NotificationManagerCompat
import androidx.core.app.RemoteInput

/** Stores the note typed into the notification; the app attaches it to the call's task. */
class CallNoteReplyReceiver : BroadcastReceiver() {
    override fun onReceive(context: Context, intent: Intent) {
        val text = RemoteInput.getResultsFromIntent(intent)?.getCharSequence(CallNotes.KEY_REPLY)?.toString()
        if (!text.isNullOrBlank()) {
            CallNotes.saveNote(context, text, intent.getLongExtra(CallNotes.EXTRA_CALL_END, System.currentTimeMillis()))
        }
        NotificationManagerCompat.from(context).cancel(CallNotes.NOTIFICATION_ID)
    }
}
