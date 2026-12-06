<?php

namespace App\Notifications;

class ContributionAmountChangedNotification extends SimpleNotification
{
    public function __construct(
        public float $from,
        public float $to,
        public string $reason,
    ) {}

    public function title(): string
    {
        return 'Monthly contribution updated';
    }

    public function body(): string
    {
        return 'The Treasurer changed your monthly contribution from ₦'.number_format($this->from, 2)
            .' to ₦'.number_format($this->to, 2).'. Reason: '.$this->reason;
    }

    public function url(): ?string
    {
        return route('my-savings');
    }
}
