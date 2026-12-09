<?php

declare(strict_types=1);

namespace TaskMan;

/**
 * 1.7 hook points. Tasks/Sync call these after a change has been written; each listener class is optional and
 * implements any of: onCreated(Actor, array $task), onChanged(Actor, array $before, array $after),
 * onStatus(Actor, array $before, string $status), onAssigned(Actor, array $task, list<int> $newPersonIds),
 * onDeleted(Actor, array $task). A listener failure never breaks the write (logged to error_log).
 */
final class TaskEvents
{
    private const LISTENERS = [
        'TaskMan\\TaskLinks',      // chained-delay alerts (server core)
        'TaskMan\\Recurrence',     // next instance on done (scheduling)
        'TaskMan\\Reminders',      // reschedule reminders (scheduling)
        'TaskMan\\Notify',         // assignment / mention / status notices to people (scheduling)
        'TaskMan\\GoogleCalendar', // optional calendar push (scheduling)
    ];

    private static int $depth = 0;

    public static function created(Actor $a, array $task): void
    {
        self::fire('onCreated', [$a, $task]);
    }

    public static function changed(Actor $a, array $before, array $after): void
    {
        self::fire('onChanged', [$a, $before, $after]);
    }

    public static function status(Actor $a, array $before, string $status): void
    {
        self::fire('onStatus', [$a, $before, $status]);
    }

    /** @param list<int> $newPersonIds */
    public static function assigned(Actor $a, array $task, array $newPersonIds): void
    {
        if ($newPersonIds) {
            self::fire('onAssigned', [$a, $task, $newPersonIds]);
        }
    }

    public static function deleted(Actor $a, array $task): void
    {
        self::fire('onDeleted', [$a, $task]);
    }

    private static function fire(string $method, array $args): void
    {
        if (self::$depth > 3) {
            return; // listeners that write tasks must not loop
        }
        self::$depth++;
        try {
            foreach (self::LISTENERS as $class) {
                if (class_exists($class) && method_exists($class, $method)) {
                    try {
                        $class::$method(...$args);
                    } catch (\Throwable $e) {
                        error_log("TaskEvents $class::$method: " . $e->getMessage());
                    }
                }
            }
        } finally {
            self::$depth--;
        }
    }
}
