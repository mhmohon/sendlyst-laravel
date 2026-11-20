<?php

namespace Sendlyst\Laravel\Contracts;

use Sendlyst\Laravel\SendlystManager;
use Illuminate\Database\Eloquent\Model;

/**
 * Turns a row into a Sendlyst record when a column map is not enough, e.g.
 * a table of stored webhook bodies. Named in config: 'using' => [Mapper::class].
 */
interface RecordMapper
{
    /**
     * @param  array<string, mixed>  $mapping  the model's entry in sendlyst.sync.models
     * @return array<string, mixed>|null the record, or null when this row is not one this mapper knows
     */
    public function map(Model $model, array $mapping, SendlystManager $sendlyst): ?array;
}
