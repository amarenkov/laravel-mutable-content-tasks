<?php

namespace Amarenkov\MutableContentTasks\Tests\Feature;

use DomainException;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;

use Amarenkov\MutableContent\Domain\Log\LogData;
use Amarenkov\MutableContent\Helpers\LogHelper;

use Amarenkov\MutableContentTasks\Events\ParticipantAdded;
use Amarenkov\MutableContentTasks\Events\ParticipantRemoved;
use Amarenkov\MutableContentTasks\Events\PointCreated;
use Amarenkov\MutableContentTasks\Events\PointClosed;
use Amarenkov\MutableContentTasks\Events\PointDeleted;
use Amarenkov\MutableContentTasks\Events\PointMoved;
use Amarenkov\MutableContentTasks\Events\PointReopened;
use Amarenkov\MutableContentTasks\Events\PointUpdated;
use Amarenkov\MutableContentTasks\Lovs\ParticipantRole;
use Amarenkov\MutableContentTasks\Lovs\PointStatus;
use Amarenkov\MutableContentTasks\Lovs\PointType;
use Amarenkov\MutableContentTasks\Models\Actor;
use Amarenkov\MutableContentTasks\Models\Participant;
use Amarenkov\MutableContentTasks\Models\Point;
use Amarenkov\MutableContentTasks\Models\TimeEntry;
use Amarenkov\MutableContentTasks\Services\Points;
use Amarenkov\MutableContentTasks\Services\Time;

use Amarenkov\MutableContentTasks\Tests\Fixtures\Models\User;
use Amarenkov\MutableContentTasks\Tests\TestCase;

class ServicesTest extends TestCase
{
    public function test_update_does_not_change_the_parent(): void
    {
        $parent = Points::new(PointType::TASK)->fields([Point::FIELD_EXCERPT => 'Parent'])->save();
        $child = Points::new(PointType::TASK)->in($parent)->fields([Point::FIELD_EXCERPT => 'Child'])->save();

        $this->expectException(DomainException::class);

        Points::of($parent)->update([Point::FIELD_PARENT_ID => $child->id]);
    }

    public function test_sync_removes_a_participant_whose_actor_is_deleted(): void
    {
        $point = Points::new(PointType::TASK)->fields([Point::FIELD_EXCERPT => 'Task'])->save();
        $gone = $this->otherActor();

        Points::of($point)->addParticipant($gone, ParticipantRole::EXECUTOR);
        $gone->delete();

        Points::of($point)->syncParticipants(ParticipantRole::EXECUTOR, []);

        $this->assertSame(0, $point->participants()->whereField(Participant::FIELD_ROLE, ParticipantRole::EXECUTOR)->count());
    }

    public function test_actor_of_a_deleted_one_comes_back(): void
    {
        $actor = $this->otherActor();
        $actor->delete();

        $this->assertSame($actor->id, $this->otherActor()->id);
    }

    public function test_one_line_excerpt_keeps_words_apart(): void
    {
        $point = Points::new(PointType::TASK)->fields([Point::FIELD_EXCERPT => "First\r\nsecond"])->save();

        $this->assertSame('First second', $point->oneLineExcerpt());
    }

    protected const EVENTS = [
        PointCreated::class,
        PointUpdated::class,
        PointMoved::class,
        PointDeleted::class,
        PointClosed::class,
        PointReopened::class,
        ParticipantAdded::class,
        ParticipantRemoved::class,
    ];

    protected function otherActor(): Actor
    {
        $user = User::query()->firstOrCreate(['email' => 'executor@example.com'], ['name' => 'Executor', 'password' => 'secret']);

        return Actor::forUser($user);
    }

    public function test_new_point_makes_its_creator_the_author(): void
    {
        Event::fake(self::EVENTS);

        $actor = Actor::forUser($this->user);

        $task = Points::new(PointType::TASK)->by($actor)->fields(['description' => 'Rewrite the app'])->save();
        $part = Points::new(PointType::TASK)->in($task)->fields(['description' => 'Models'])->save();

        $this->assertSame('Rewrite the app', $task->fresh()->{Point::FIELD_EXCERPT});
        $this->assertSame([$part->id], $task->children()->pluck('id')->all());

        $author = $task->participants()->first();

        $this->assertSame($actor->id, (int)$author->{Participant::FIELD_ACTOR_ID});
        $this->assertSame(ParticipantRole::AUTHOR, $author->{Participant::FIELD_ROLE});
        $this->assertSame(0, $part->participants()->count());

        $this->assertSame($this->user->id, (int)LogHelper::query(Point::class)->where(LogHelper::COLUMN_ENTITY_ID, $task->id)->first()->{LogHelper::COLUMN_USER_ID});

        Event::assertDispatched(PointCreated::class, fn (PointCreated $event) => $event->pointId === $task->id && $event->actorId === $actor->id);
        Event::assertDispatched(PointCreated::class, fn (PointCreated $event) => $event->pointId === $part->id && $event->actorId === null);
        Event::assertDispatchedTimes(ParticipantAdded::class, 1);
    }

    public function test_update_reports_only_real_changes(): void
    {
        Event::fake(self::EVENTS);

        $point = Points::new(PointType::TASK)->fields(['description' => 'Draft'])->save();

        Points::of($point)->update(['description' => 'Draft']);

        Event::assertNotDispatched(PointUpdated::class);

        Points::of($point)->by(Actor::forUser($this->user))->logComment('Typo')->update([Point::FIELD_EXCERPT => 'Final']);

        Event::assertDispatched(PointUpdated::class, fn (PointUpdated $event) => !$event->changes->isEmpty() && $event->pointId === $point->id);

        $entry = LogHelper::query(Point::class)
            ->where(LogHelper::COLUMN_ENTITY_ID, $point->id)
            ->orderByDesc(LogHelper::COLUMN_ID)
            ->first();
        $data = LogHelper::decode($entry->{LogHelper::COLUMN_DATA});

        $this->assertSame('Typo', $data[LogData::COMMENT] ?? null);
        $this->assertSame($this->user->id, (int)$entry->{LogHelper::COLUMN_USER_ID});
    }

    public function test_move_refuses_cycles(): void
    {
        Event::fake(self::EVENTS);

        $task = Points::new(PointType::TASK)->fields([Point::FIELD_EXCERPT => 'Point'])->save();
        $part = Points::new(PointType::TASK)->in($task)->fields([Point::FIELD_EXCERPT => 'Point'])->save();
        $other = Points::new(PointType::TASK)->fields([Point::FIELD_EXCERPT => 'Point'])->save();

        Points::of($part)->moveTo($other);

        $this->assertSame($other->id, $part->fresh()->parent->id);
        Event::assertDispatched(PointMoved::class, fn (PointMoved $event) => $event->fromParentId === $task->id && $event->toParentId === $other->id);

        Points::of($part)->moveTo(null);

        $this->assertNull($part->fresh()->parent);

        $this->expectException(DomainException::class);

        Points::of($task)->moveTo(Points::new(PointType::COMMENT)->in($task)->fields([Point::FIELD_EXCERPT => 'Point'])->save());
    }

    public function test_delete_refuses_points_with_children(): void
    {
        Event::fake(self::EVENTS);

        $task = Points::new(PointType::TASK)->fields([Point::FIELD_EXCERPT => 'Point'])->save();
        $part = Points::new(PointType::TASK)->in($task)->fields([Point::FIELD_EXCERPT => 'Point'])->save();

        try {
            Points::of($task)->delete();
            $this->fail('A point with children was deleted');
        } catch (DomainException) {
        }

        Points::of($part)->delete();
        Points::of($task)->delete();

        $this->assertNull(Point::query()->find($task->id));
        Event::assertDispatchedTimes(PointDeleted::class, 2);
    }

    public function test_participants_are_added_and_removed(): void
    {
        Event::fake(self::EVENTS);

        $author = Actor::forUser($this->user);
        $executor = $this->otherActor();

        $task = Points::new(PointType::TASK)->fields([Point::FIELD_EXCERPT => 'Point'])->save();

        Points::of($task)->by($author)->addParticipant($executor, ParticipantRole::EXECUTOR);

        Event::assertDispatched(ParticipantAdded::class, fn (ParticipantAdded $event) => $event->participantActorId === $executor->id && $event->actorId === $author->id);

        Points::of($task)->by($author)->removeParticipant($executor, ParticipantRole::EXECUTOR);

        $this->assertSame(0, $task->participants()->count());
        Event::assertDispatched(ParticipantRemoved::class, fn (ParticipantRemoved $event) => $event->role === ParticipantRole::EXECUTOR);

        Points::of($task)->addParticipant($executor, ParticipantRole::EXECUTOR);

        $this->assertSame(1, $task->participants()->count());

        $this->expectException(DomainException::class);

        Points::of($task)->removeParticipant($executor, ParticipantRole::AUTHOR);
    }

    public function test_participants_of_a_role_are_synced(): void
    {
        Event::fake(self::EVENTS);

        $me = Actor::forUser($this->user);
        $other = $this->otherActor();
        $task = Points::new(PointType::TASK)->fields([Point::FIELD_EXCERPT => 'Point'])->save();

        Points::of($task)->by($me)->syncParticipants(ParticipantRole::EXECUTOR, [$me]);
        Points::of($task)->by($me)->syncParticipants(ParticipantRole::EXECUTOR, [$me]);

        $this->assertSame([$task->id], Point::query()->whereParticipant($me, ParticipantRole::EXECUTOR)->pluck('id')->all());
        Event::assertDispatchedTimes(ParticipantAdded::class, 1);

        Points::of($task)->by($me)->syncParticipants(ParticipantRole::EXECUTOR, [$other]);

        $this->assertSame([], Point::query()->whereParticipant($me, ParticipantRole::EXECUTOR)->pluck('id')->all());
        $this->assertSame([$task->id], Point::query()->whereParticipant($other, ParticipantRole::EXECUTOR)->pluck('id')->all());
        Event::assertDispatched(ParticipantRemoved::class, fn (ParticipantRemoved $event) => $event->participantActorId === $me->id);

        Points::of($task)->syncParticipants(ParticipantRole::EXECUTOR, []);

        $this->assertSame(0, $task->participants()->count());
    }

    public function test_close_stops_the_time_and_reopen_opens_again(): void
    {
        Event::fake(self::EVENTS);

        $actor = Actor::forUser($this->user);
        $other = $this->otherActor();

        $task = Points::new(PointType::TASK)->by($actor)->fields(['excerpt' => 'Release'])->save();
        $old = Points::new(PointType::TASK)->fields(['excerpt' => 'Legacy'])->save();
        $old->fill([Point::FIELD_STATUS => null])->save();

        $this->assertSame(PointStatus::OPEN, $task->fresh()->{Point::FIELD_STATUS});
        $this->assertFalse($old->fresh()->isClosed());

        Time::of($actor)->on($task)->start();
        Time::of($other)->on($task)->start();

        Points::of($task)->by($actor)->close();
        Points::of($task)->by($actor)->close();

        $this->assertTrue($task->fresh()->isClosed());
        $this->assertNull(TimeEntry::running($actor));
        $this->assertNull(TimeEntry::running($other));
        Event::assertDispatchedTimes(PointClosed::class, 1);
        Event::assertDispatched(PointClosed::class, fn (PointClosed $event) => $event->pointId === $task->id && $event->actorId === $actor->id);

        $this->assertSame([$old->id], Point::query()->whereOpen()->whereIn('id', [$task->id, $old->id])->pluck('id')->all());
        $this->assertSame([$task->id], Point::query()->whereClosed()->whereIn('id', [$task->id, $old->id])->pluck('id')->all());

        try {
            Time::of($actor)->on($task)->start();
            $this->fail('Time started on a closed point');
        } catch (DomainException $exception) {
            $this->assertSame(__('mutable-content-tasks::tasks.point_closed'), $exception->getMessage());
        }

        Points::of($task)->by($actor)->reopen();
        Points::of($task)->by($actor)->reopen();

        $this->assertFalse($task->fresh()->isClosed());
        Event::assertDispatchedTimes(PointReopened::class, 1);
        $this->assertTrue(Time::of($actor)->on($task)->start()->isRunning());
    }

    public function test_time_starts_and_stops_at_a_moment_in_the_past(): void
    {
        $actor = Actor::forUser($this->user);
        $first = Points::new(PointType::TASK)->by($actor)->fields(['excerpt' => 'First'])->save();
        $second = Points::new(PointType::TASK)->by($actor)->fields(['excerpt' => 'Second'])->save();
        $failure = function (callable $action): ?string {
            try {
                $action();
            } catch (DomainException $exception) {
                return $exception->getMessage();
            }

            return null;
        };

        Carbon::setTestNow('2026-10-12 10:30:00');

        $entry = Time::of($actor)->on($first)->at(Carbon::parse('2026-10-12 10:00:00'))->start();
        $this->assertSame(1800, $entry->seconds());

        $next = Time::of($actor)->on($second)->at(Carbon::parse('2026-10-12 10:10:00.700'))->start();
        $this->assertSame(600, $entry->fresh()->seconds());
        $this->assertSame('2026-10-12 10:10:00', $next->getDateTime(TimeEntry::FIELD_FROM)->format('Y-m-d H:i:s'));

        $this->assertSame(__('mutable-content-tasks::tasks.time_tracked_later'), $failure(fn () => Time::of($actor)->at(Carbon::parse('2026-10-12 10:05:00'))->stop()));
        $this->assertSame(__('mutable-content-tasks::tasks.time_tracked_later'), $failure(fn () => Time::of($actor)->on($first)->at(Carbon::parse('2026-10-12 10:05:00'))->start()));
        $this->assertSame(__('mutable-content-tasks::tasks.time_in_future'), $failure(fn () => Time::of($actor)->at(Carbon::parse('2026-10-12 11:00:00'))->stop()));
        $this->assertTrue($next->fresh()->isRunning());

        $this->assertSame(1200, Time::of($actor)->at(Carbon::parse('2026-10-12 10:30:00'))->stop()->seconds());
        $this->assertNull(Time::of($actor)->at(Carbon::parse('2026-10-12 10:05:00'))->stop());
        $this->assertSame(__('mutable-content-tasks::tasks.time_tracked_later'), $failure(fn () => Time::of($actor)->on($first)->at(Carbon::parse('2026-10-12 10:20:00'))->start()));

        Carbon::setTestNow();
    }
}
