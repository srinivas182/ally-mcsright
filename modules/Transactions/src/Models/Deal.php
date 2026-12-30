<?php

declare(strict_types=1);

namespace Modules\Transactions\Models;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Modules\Core\Support\Connections;
use Modules\Core\Tenancy\Concerns\BelongsToTenant;
use Modules\Core\Tenancy\Concerns\BindsForViewer;
use Modules\Core\Tenancy\Concerns\HasPublicUlid;
use Modules\Transactions\DealAccess;

/**
 * @property int $id
 * @property string $ulid
 * @property int $tenant_id
 * @property string $type
 * @property string $status
 * @property int $agent_user_id
 * @property int|null $contact_id
 * @property string|null $property_type
 * @property string|null $financing
 * @property string|null $setup_status
 * @property string $street
 * @property string|null $city
 * @property string $state_code
 * @property string|null $postal_code
 * @property string|null $mls_number
 * @property int $price_cents
 * @property int $gci_cents
 * @property CarbonImmutable|null $contract_date
 * @property CarbonImmutable|null $closing_date
 * @property CarbonImmutable|null $closed_on
 * @property string|null $cancel_reason
 * @property int|null $calculation_id
 * @property int|null $paired_deal_id DA1: the other side of a dual deal
 * @property CarbonImmutable|null $locked_at
 * @property string|null $imported_from
 * @property array<string, mixed>|null $pay_overrides
 * @property string|null $money_status
 * @property string|null $money_note
 * @property string|null $paid_fingerprint
 * @property bool $agent_paid_outside
 * @property array<string, mixed>|null $contract_answers CA1: the contract assistant's answers
 */
final class Deal extends Model
{
    use BelongsToTenant;
    use BindsForViewer;
    use HasPublicUlid;

    protected $table = 'tx_deals';

    protected $fillable = ['type', 'status', 'agent_user_id', 'contact_id', 'street', 'city', 'state_code', 'postal_code', 'mls_number', 'price_cents', 'gci_cents', 'contract_date', 'closing_date', 'closed_on', 'cancel_reason', 'calculation_id', 'locked_at', 'created_by', 'imported_from', 'pay_overrides', 'money_status', 'money_note', 'paid_fingerprint', 'agent_paid_outside', 'property_type', 'financing', 'setup_status', 'paired_deal_id'];

    public function getConnectionName(): ?string
    {
        return Connections::cell() ?? parent::getConnectionName();
    }

    /**
     * @return array<string, string>
     */
    /**
     * QA 28 Dec (Story 7 #5, #6, #12): "4512 Evergreen Street," is saved and shown as "4512 Evergreen Street", so the
     * offer page, emails and statements never read "Street,, Bellaire" or "Street,.".
     *
     * @return Attribute<string, string>
     */
    protected function street(): Attribute
    {
        return Attribute::make(get: fn (?string $v): string => self::tidy((string) $v), set: fn (?string $v): string => self::tidy((string) $v));
    }

    /** @return Attribute<string|null, string|null> */
    protected function city(): Attribute
    {
        return Attribute::make(get: fn (?string $v): ?string => $v === null ? null : self::tidy($v), set: fn (?string $v): ?string => $v === null ? null : self::tidy($v));
    }

    public static function tidy(string $text): string
    {
        return trim((string) preg_replace(['/\s+/', '/\s*,\s*,+/', '/[\s,.;]+$/'], [' ', ',', ''], trim($text)));
    }

    protected function casts(): array
    {
        return ['pay_overrides' => 'array', 'contract_answers' => 'array', 'agent_paid_outside' => 'boolean', 'contract_date' => 'immutable_date', 'closing_date' => 'immutable_date', 'closed_on' => 'immutable_date', 'locked_at' => 'immutable_datetime'];
    }

    /** SX1: as DealAccess (the agent's own deals and deals they share, or every deal for a reviewer). */
    public static function viewable(Builder $query, User $user): Builder
    {
        if (DealAccess::reviewer($user)) {
            return $query;
        }
        $me = DealAccess::actingFor($user);
        $model = $query->getModel();

        // CM5: co-agents on the deal too.
        return $query->where(fn (Builder $w) => $w->where($model->qualifyColumn('agent_user_id'), $me)
            ->orWhereIn($model->qualifyColumn('id'), DB::connection(Connections::cell())->table('tx_deal_agents')->where('user_id', $me)->select('deal_id')));
    }
}
