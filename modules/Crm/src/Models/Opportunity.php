<?php

declare(strict_types=1);

namespace Modules\Crm\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Core\Support\Connections;
use Modules\Core\Tenancy\Concerns\BelongsToTenant;
use Modules\Core\Tenancy\Concerns\HasPublicUlid;

/**
 * OP1: one card in a pipeline: a person buying, selling or anything else the brokerage tracks, with its own stage,
 * value, expected close, home, agent and source. A person can have several (buying and selling at once).
 *
 * @property int $id
 * @property string $ulid
 * @property int $tenant_id
 * @property int $contact_id
 * @property int $pipeline_id
 * @property int $stage_id
 * @property int|null $owner_user_id
 * @property string|null $title
 * @property int|null $value_cents
 * @property CarbonImmutable|null $expected_close
 * @property string|null $property
 * @property string|null $source
 * @property int|null $lead_id
 * @property int|null $deal_id
 * @property string $status open | won | lost
 * @property CarbonImmutable|null $stage_changed_at
 * @property CarbonImmutable|null $closed_at
 * @property CarbonImmutable|null $created_at
 * @property-read Contact|null $contact
 * @property-read Stage|null $stage
 * @property-read Pipeline|null $pipeline
 */
final class Opportunity extends Model
{
    use BelongsToTenant;
    use HasPublicUlid;

    public const STATUSES = ['open', 'won', 'lost'];

    protected $table = 'crm_opportunities';

    protected $fillable = ['contact_id', 'pipeline_id', 'stage_id', 'owner_user_id', 'title', 'value_cents', 'expected_close', 'property', 'source', 'lead_id', 'deal_id',
        'status', 'stage_changed_at', 'closed_at'];

    public function getConnectionName(): ?string
    {
        return Connections::cell() ?? parent::getConnectionName();
    }

    protected function casts(): array
    {
        return ['expected_close' => 'immutable_date', 'stage_changed_at' => 'immutable_datetime', 'closed_at' => 'immutable_datetime', 'value_cents' => 'integer'];
    }

    /** @return BelongsTo<Contact, $this> */
    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }

    /** @return BelongsTo<Stage, $this> */
    public function stage(): BelongsTo
    {
        return $this->belongsTo(Stage::class);
    }

    /** @return BelongsTo<Pipeline, $this> */
    public function pipeline(): BelongsTo
    {
        return $this->belongsTo(Pipeline::class);
    }
}
