package ir.tapik.taskman

import android.app.PendingIntent
import android.appwidget.AppWidgetManager
import android.appwidget.AppWidgetProvider
import android.content.ComponentName
import android.content.Context
import android.content.Intent
import android.graphics.Color
import android.net.Uri
import android.view.View
import android.widget.RemoteViews

/**
 * Home-screen widget: my overdue + today's tasks. Tap a task to open it in the app; tap the box to finish it
 * (works with the app closed: the tick is queued in WidgetStore and applied + synced by the app later).
 */
class TaskListWidget : AppWidgetProvider() {
    override fun onUpdate(context: Context, manager: AppWidgetManager, appWidgetIds: IntArray) {
        val views = build(context)
        for (id in appWidgetIds) manager.updateAppWidget(id, views)
    }

    override fun onReceive(context: Context, intent: Intent) {
        super.onReceive(context, intent)
        if (intent.action == WidgetStore.ACTION_DONE) {
            val taskId = intent.getStringExtra(WidgetStore.EXTRA_TASK_ID) ?: return
            WidgetStore.markDone(context, taskId)
            updateAll(context)
        }
    }

    companion object {
        private val ROWS = intArrayOf(R.id.row0, R.id.row1, R.id.row2, R.id.row3, R.id.row4, R.id.row5)
        private val BODIES = intArrayOf(R.id.body0, R.id.body1, R.id.body2, R.id.body3, R.id.body4, R.id.body5)
        private val TITLES = intArrayOf(R.id.title0, R.id.title1, R.id.title2, R.id.title3, R.id.title4, R.id.title5)
        private val SUBS = intArrayOf(R.id.sub0, R.id.sub1, R.id.sub2, R.id.sub3, R.id.sub4, R.id.sub5)
        private val CHECKS = intArrayOf(R.id.check0, R.id.check1, R.id.check2, R.id.check3, R.id.check4, R.id.check5)

        private const val IMMUTABLE = PendingIntent.FLAG_UPDATE_CURRENT or PendingIntent.FLAG_IMMUTABLE

        fun updateAll(c: Context) {
            val manager = AppWidgetManager.getInstance(c)
            val ids = manager.getAppWidgetIds(ComponentName(c, TaskListWidget::class.java))
            if (ids.isEmpty()) return
            val views = build(c)
            for (id in ids) manager.updateAppWidget(id, views)
        }

        private fun openApp(c: Context, extraKey: String?, value: String?, requestCode: Int): PendingIntent {
            val i = Intent(c, MainActivity::class.java).apply {
                action = Intent.ACTION_VIEW
                addFlags(Intent.FLAG_ACTIVITY_NEW_TASK or Intent.FLAG_ACTIVITY_SINGLE_TOP)
                if (extraKey != null && value != null) {
                    putExtra(extraKey, value)
                    data = Uri.parse("taskman://widget/$extraKey/${Uri.encode(value)}")
                } else {
                    data = Uri.parse("taskman://widget/open")
                }
            }
            return PendingIntent.getActivity(c, requestCode, i, IMMUTABLE)
        }

        fun build(c: Context): RemoteViews {
            val store = WidgetStore.read(c)
            val v = RemoteViews(c.packageName, R.layout.widget_tasks)
            v.setTextViewText(R.id.header_title, store.title ?: c.getString(R.string.widget_tasks_title))
            v.setOnClickPendingIntent(R.id.header_title, openApp(c, null, null, 10))
            v.setOnClickPendingIntent(R.id.header_add, openApp(c, WidgetStore.EXTRA_QUICK_CAPTURE, "text", 11))
            v.setViewVisibility(R.id.empty, if (store.items.isEmpty()) View.VISIBLE else View.GONE)
            v.setTextViewText(R.id.empty, store.empty ?: c.getString(R.string.widget_tasks_empty))
            for (i in ROWS.indices) {
                val item = store.items.getOrNull(i)
                if (item == null) {
                    v.setViewVisibility(ROWS[i], View.GONE)
                    continue
                }
                v.setViewVisibility(ROWS[i], View.VISIBLE)
                v.setTextViewText(TITLES[i], item.title)
                v.setTextColor(TITLES[i], if (item.priority >= 3) Color.parseColor("#B3261E") else Color.parseColor("#1C1B1F"))
                v.setTextViewText(SUBS[i], item.sub)
                v.setViewVisibility(SUBS[i], if (item.sub.isEmpty()) View.GONE else View.VISIBLE)
                v.setTextColor(SUBS[i], if (item.overdue) Color.parseColor("#B3261E") else Color.parseColor("#5F6368"))
                v.setOnClickPendingIntent(BODIES[i], openApp(c, WidgetStore.EXTRA_OPEN_TASK, item.id, 100 + i))
                val done = Intent(c, TaskListWidget::class.java).apply {
                    action = WidgetStore.ACTION_DONE
                    data = Uri.parse("taskman://widget/done/${Uri.encode(item.id)}")
                    putExtra(WidgetStore.EXTRA_TASK_ID, item.id)
                }
                v.setOnClickPendingIntent(CHECKS[i], PendingIntent.getBroadcast(c, 200 + i, done, IMMUTABLE))
            }
            val more = store.more + (store.items.size - ROWS.size).coerceAtLeast(0)
            v.setViewVisibility(R.id.more, if (more > 0) View.VISIBLE else View.GONE)
            v.setTextViewText(R.id.more, c.getString(R.string.widget_tasks_more, more))
            v.setOnClickPendingIntent(R.id.more, openApp(c, null, null, 12))
            return v
        }
    }
}
