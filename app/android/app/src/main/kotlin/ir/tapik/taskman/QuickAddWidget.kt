package ir.tapik.taskman

import android.app.PendingIntent
import android.appwidget.AppWidgetManager
import android.appwidget.AppWidgetProvider
import android.content.ComponentName
import android.content.Context
import android.content.Intent
import android.net.Uri
import android.widget.RemoteViews

/**
 * Home-screen widget with three buttons: text, voice, photo. Each opens the app's quick capture screen
 * (/quick-capture?mode=…), which saves straight into the inbox (offline-first) and syncs later.
 */
class QuickAddWidget : AppWidgetProvider() {
    override fun onUpdate(context: Context, manager: AppWidgetManager, appWidgetIds: IntArray) {
        val views = build(context)
        for (id in appWidgetIds) manager.updateAppWidget(id, views)
    }

    companion object {
        fun updateAll(c: Context) {
            val manager = AppWidgetManager.getInstance(c)
            val ids = manager.getAppWidgetIds(ComponentName(c, QuickAddWidget::class.java))
            if (ids.isEmpty()) return
            val views = build(c)
            for (id in ids) manager.updateAppWidget(id, views)
        }

        private fun capture(c: Context, mode: String, requestCode: Int): PendingIntent {
            val i = Intent(c, MainActivity::class.java).apply {
                action = Intent.ACTION_VIEW
                data = Uri.parse("taskman://widget/capture/$mode")
                putExtra(WidgetStore.EXTRA_QUICK_CAPTURE, mode)
                addFlags(Intent.FLAG_ACTIVITY_NEW_TASK or Intent.FLAG_ACTIVITY_SINGLE_TOP)
            }
            return PendingIntent.getActivity(
                c, requestCode, i, PendingIntent.FLAG_UPDATE_CURRENT or PendingIntent.FLAG_IMMUTABLE
            )
        }

        fun build(c: Context): RemoteViews {
            val v = RemoteViews(c.packageName, R.layout.widget_quick_add)
            v.setOnClickPendingIntent(R.id.quick_text, capture(c, "text", 301))
            v.setOnClickPendingIntent(R.id.quick_voice, capture(c, "voice", 302))
            v.setOnClickPendingIntent(R.id.quick_photo, capture(c, "photo", 303))
            return v
        }
    }
}
