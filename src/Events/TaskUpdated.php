<?php

namespace CharlesStOlive\FilamentTma\Events;

use CharlesStOlive\FilamentTma\Models\ProjectTask;
use CharlesStOlive\FilamentTma\Workflow\Context;
use Illuminate\Foundation\Events\Dispatchable;

class TaskUpdated
{
    use Dispatchable;

    /** @param  array<int, string>  $fields  les champs changés */
    public function __construct(public ProjectTask $task, public ?Context $context = null, public array $fields = []) {}
}
