<?php

declare(strict_types=1);

namespace App\Agent;

/** Rejection details are technical metadata derived by the host. */
final class AgentAnswerSubmissionException extends \UnexpectedValueException
{
    public function __construct(string $message, public readonly string $reason, public readonly array $details = [])
    {
        parent::__construct($message);
    }

    public function diagnostics(): array
    {
        return ['submission_error' => $this->reason, ...$this->details];
    }
}
