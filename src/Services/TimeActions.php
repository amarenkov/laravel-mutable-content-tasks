<?php

namespace Amarenkov\MutableContentTasks\Services;

use DomainException;

use Carbon\CarbonInterface;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

use Amarenkov\MutableContentTasks\Events\TimeEntryStarted;
use Amarenkov\MutableContentTasks\Events\TimeEntryStopped;
use Amarenkov\MutableContentTasks\Models\Actor;
use Amarenkov\MutableContentTasks\Models\Point;
use Amarenkov\MutableContentTasks\Models\TimeEntry;
use Amarenkov\MutableContentTasks\Services\Concerns\ActsAs;

/**
 * Time tracking of an actor; by default the actor itself does it.
 */
class TimeActions
{
    use ActsAs;

    // protected
    protected ?Point $point = null;

    protected ?string $comment = null;

    protected ?Carbon $at = null;

    // public
    public function __construct(
        protected Actor $worker
    )
    {
        $this->actor = $worker;
    }

    public function on(?Point $point): static
    {
        $this->point = $point;

        return $this;
    }

    /**
     * Comment of the time entry itself.
     */
    public function comment(?string $comment): static
    {
        $this->comment = $comment;

        return $this;
    }

    /**
     * Moment of start or stop in the past instead of now, e.g. an action queued offline.
     */
    public function at(?CarbonInterface $at): static
    {
        $this->at = $at ? Carbon::instance($at)->startOfSecond() : null;

        return $this;
    }

    /**
     * Start an entry now (or at the moment given by at()), stopping the running one; an entry already running on the
     * same point goes on.
     *
     * @throws DomainException when the point is closed, the moment is in the future or time is tracked after it
     */
    public function start(): TimeEntry
    {
        if ($this->point?->isClosed()) {
            throw new DomainException(__('mutable-content-tasks::tasks.point_closed'));
        }

        return DB::transaction(function () {
            $running = TimeEntry::running($this->worker);

            if ($running && $running->pointId() === $this->point?->id) {
                return $running;
            }

            $now = $this->moment();

            $this->stopAt($now);

            $entry = new TimeEntry();
            $entry->fill([
                TimeEntry::FIELD_ACTOR_ID => $this->worker->id,
                TimeEntry::FIELD_FROM => $now,
                TimeEntry::FIELD_POINT_ID => $this->point?->id,
                TimeEntry::FIELD_COMMENT => $this->comment,
            ]);
            $this->prepareLog($entry);
            $entry->save();

            event(new TimeEntryStarted($entry->id, $this->worker->id, $this->point?->id));

            return $entry;
        });
    }

    /**
     * Stop the running entry now (or at the moment given by at()); null if nothing is running.
     *
     * @throws DomainException when the moment is in the future or time is tracked after it
     */
    public function stop(): ?TimeEntry
    {
        return DB::transaction(fn () => TimeEntry::running($this->worker) ? $this->stopAt($this->moment()) : null);
    }

    // protected
    protected function moment(): Carbon
    {
        $now = Carbon::now();

        if ($this->at === null) {
            return $now;
        }

        if ($this->at > $now) {
            throw new DomainException(__('mutable-content-tasks::tasks.time_in_future'));
        }

        $later = TimeEntry::query()
            ->whereField(TimeEntry::FIELD_ACTOR_ID, $this->worker->id)
            ->where(fn ($query) => $query->whereField(TimeEntry::FIELD_FROM, '>=', $this->at)->orWhereField(TimeEntry::FIELD_TO, '>', $this->at))
            ->exists();

        if ($later) {
            throw new DomainException(__('mutable-content-tasks::tasks.time_tracked_later'));
        }

        return $this->at->copy();
    }

    protected function stopAt(Carbon $at): ?TimeEntry
    {
        $entry = TimeEntry::running($this->worker);

        if (!$entry) {
            return null;
        }

        $entry->{TimeEntry::FIELD_TO} = $at;
        $this->prepareLog($entry);
        $entry->save();

        event(new TimeEntryStopped($entry->id, $this->worker->id, $entry->pointId(), $entry->seconds()));

        return $entry;
    }
}
