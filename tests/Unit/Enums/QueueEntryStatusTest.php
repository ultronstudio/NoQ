<?php

namespace Tests\Unit\Enums;

use App\Enums\QueueEntryStatus;
use Tests\TestCase;

class QueueEntryStatusTest extends TestCase
{
    public function test_waiting_can_only_be_called_or_cancelled(): void
    {
        $this->assertSame([QueueEntryStatus::Called, QueueEntryStatus::Cancelled], QueueEntryStatus::Waiting->allowedTransitions());
    }

    public function test_called_expects_the_visitor_to_arrive_or_not(): void
    {
        $this->assertSame(
            [QueueEntryStatus::Serving, QueueEntryStatus::Cancelled, QueueEntryStatus::NoShow],
            QueueEntryStatus::Called->allowedTransitions(),
        );
    }

    public function test_serving_ends_completed_or_cancelled(): void
    {
        $this->assertSame([QueueEntryStatus::Completed, QueueEntryStatus::Cancelled], QueueEntryStatus::Serving->allowedTransitions());
    }

    public function test_every_badge_label_is_a_single_word(): void
    {
        foreach (QueueEntryStatus::cases() as $status) {
            $this->assertStringNotContainsString(' ', $status->label());
        }
    }

    public function test_called_cannot_transition_back_to_waiting(): void
    {
        $this->assertFalse(QueueEntryStatus::Called->canTransitionTo(QueueEntryStatus::Waiting));
    }

    public function test_terminal_statuses_allow_no_further_transition(): void
    {
        foreach ([QueueEntryStatus::Completed, QueueEntryStatus::Cancelled, QueueEntryStatus::NoShow] as $terminal) {
            $this->assertTrue($terminal->isTerminal());
            $this->assertSame([], $terminal->allowedTransitions());

            foreach (QueueEntryStatus::cases() as $target) {
                $this->assertFalse($terminal->canTransitionTo($target));
            }
        }
    }

    public function test_waiting_and_called_are_not_terminal(): void
    {
        $this->assertFalse(QueueEntryStatus::Waiting->isTerminal());
        $this->assertFalse(QueueEntryStatus::Called->isTerminal());
    }
}
