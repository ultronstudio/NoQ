<?php

namespace App\Livewire\Concerns;

use App\Exceptions\Queue\QueueDomainException;
use App\Exceptions\UserAdministrationException;
use App\Support\Reasons;
use Closure;

trait Notifies
{
    protected function notifySuccess(string $message): void
    {
        $this->dispatch('toast', variant: 'success', message: $message);
    }

    protected function notifyError(string $message): void
    {
        $this->dispatch('toast', variant: 'error', message: $message);
    }

    /**
     * The mandatory reason of a destructive action, checked on the server.
     */
    protected function requiredReason(string $reason): ?string
    {
        $clean = Reasons::clean($reason);

        if ($clean === null) {
            $this->notifyError('Vyberte nebo napište důvod (nejvýše 500 znaků).');
        }

        return $clean;
    }

    /**
     * Runs a domain operation and reports its outcome to the user.
     */
    protected function attempt(Closure $operation, ?string $successMessage = null): bool
    {
        try {
            $operation();
        } catch (QueueDomainException $e) {
            $this->notifyError($e->userMessage());

            return false;
        } catch (UserAdministrationException $e) {
            $this->notifyError($e->getMessage());

            return false;
        }

        if ($successMessage !== null) {
            $this->notifySuccess($successMessage);
        }

        return true;
    }
}
