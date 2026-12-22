<?php

declare(strict_types=1);

namespace Modules\Crm\Models;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Modules\Core\Audit\Auditable;
use Modules\Core\Support\Connections;
use Modules\Core\Tenancy\Concerns\BelongsToTenant;
use Modules\Core\Tenancy\Concerns\BindsForViewer;
use Modules\Core\Tenancy\Concerns\HasPublicUlid;
use Modules\Crm\ContactVisibility;
use Modules\Crm\Enums\Lifecycle;
use Modules\Crm\Enums\Origin;
use Modules\Crm\Enums\Source;
use Modules\Crm\Support\ContactCounts;

/**
 * A person or company the brokerage or an agent works with. Always queried through
 * ContactVisibility (specs/crm/01): never list contacts without it.
 *
 * @property int $id
 * @property string $ulid
 * @property int $tenant_id
 * @property string $type
 * @property string $first_name
 * @property string $last_name
 * @property string|null $company_name
 * @property list<array{address: string, label: string, primary: bool}> $emails
 * @property list<array{e164: string, label: string, primary: bool, can_text: bool}> $phones
 * @property string|null $primary_email
 * @property string|null $primary_phone
 * @property string $search_name
 * @property string|null $address_line1
 * @property string|null $address_line2
 * @property string|null $city
 * @property string|null $state
 * @property string|null $zip
 * @property CarbonImmutable|null $birthday
 * @property Origin $origin
 * @property Source $source
 * @property string|null $source_detail
 * @property Lifecycle $lifecycle
 * @property int|null $owner_user_id
 * @property int|null $team_id
 * @property int|null $office_id
 * @property int|null $pipeline_id
 * @property int|null $stage_id
 * @property CarbonImmutable|null $stage_changed_at
 * @property CarbonImmutable|null $last_activity_at
 * @property bool $email_opt_in
 * @property bool $practice
 * @property bool $sms_opt_in
 * @property bool $do_not_call
 * @property string|null $sms_consent_text
 * @property string|null $sms_consent_method
 * @property CarbonImmutable|null $sms_opt_in_at
 * @property CarbonImmutable|null $sms_opt_out_at
 * @property CarbonImmutable|null $email_opt_in_at
 * @property int|null $merged_into_id
 * @property int|null $import_id
 * @property string|null $rhythm
 * @property CarbonImmutable|null $closed_on
 * @property string|null $email_status
 * @property string|null $phone_type
 * @property string|null $caller_name
 * @property CarbonImmutable|null $moved_on
 * @property string|null $moved_note
 * @property int|null $birthday_md
 * @property int|null $closed_md
 * @property CarbonImmutable|null $owner_assigned_at
 * @property CarbonImmutable|null $in_pond_since
 * @property int|null $created_by
 * @property CarbonImmutable|null $created_at
 * @property-read string $name
 */
final class Contact extends Model
{
    use Auditable;
    use BelongsToTenant;
    use BindsForViewer;
    use HasPublicUlid;
    use SoftDeletes;

    protected $table = 'crm_contacts';

    protected static string $auditAction = 'crm.contact';

    /** @var list<string> */
    protected static array $audited = ['first_name', 'last_name', 'company_name', 'primary_email', 'primary_phone', 'lifecycle', 'origin', 'source', 'owner_user_id', 'stage_id', 'do_not_call', 'sms_opt_in', 'email_opt_in', 'rhythm', 'in_pond_since'];

    /** @var list<string> */
    protected static array $auditMasked = ['primary_email', 'primary_phone'];

    protected $fillable = [
        'type', 'first_name', 'last_name', 'company_name', 'emails', 'phones', 'address_line1', 'address_line2',
        'city', 'state', 'zip', 'birthday', 'origin', 'source', 'source_detail', 'lifecycle', 'owner_user_id',
        'team_id', 'office_id', 'created_by', 'pipeline_id', 'stage_id', 'stage_changed_at', 'merged_into_id', 'import_id', 'rhythm', 'closed_on', 'owner_assigned_at', 'in_pond_since',
    ];

    public function getConnectionName(): ?string
    {
        return Connections::cell() ?? parent::getConnectionName();
    }

    protected static function booted(): void
    {
        // Normalised columns used for search and duplicate detection.
        self::saving(function (self $contact): void {
            if ($contact->isDirty('owner_user_id') && $contact->owner_user_id !== null) {
                $contact->owner_assigned_at = CarbonImmutable::now();
                $contact->in_pond_since = null;
            }
            $emails = $contact->emails;
            $phones = $contact->phones;
            $primaryEmail = collect($emails)->firstWhere('primary', true)['address'] ?? ($emails[0]['address'] ?? null);
            $primaryPhone = collect($phones)->firstWhere('primary', true)['e164'] ?? ($phones[0]['e164'] ?? null);
            $contact->primary_email = $primaryEmail !== null ? mb_strtolower($primaryEmail) : null;
            $contact->primary_phone = $primaryPhone;
            $contact->search_name = mb_strtolower(trim($contact->first_name.' '.$contact->last_name.' '.($contact->company_name ?? '')));
            // Month-and-day numbers so "birthdays / anniversaries this week" work on every database.
            $contact->birthday_md = $contact->birthday !== null ? $contact->birthday->month * 100 + $contact->birthday->day : null;
            $contact->closed_md = $contact->closed_on !== null ? $contact->closed_on->month * 100 + $contact->closed_on->day : null;
        });
        // Sprint 60: kept counts (smart lists, database health) start fresh the moment a contact changes.
        $changed = fn () => app(ContactCounts::class)->changed();
        self::saved($changed);
        // QA 22 Dec (Dinakar BUG-061): a contact moved to another agent takes their conversations along, so Messages
        // names the same owner as the contact page.
        self::saved(function (self $contact): void {
            if ($contact->wasChanged('owner_user_id') && $contact->owner_user_id !== null) {
                Conversation::query()->where('contact_id', $contact->id)->update(['assigned_user_id' => $contact->owner_user_id]);
            }
        });
        self::deleted($changed);
        self::restored($changed);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'emails' => 'array', 'phones' => 'array', 'birthday' => 'immutable_date', 'practice' => 'boolean',
            'origin' => Origin::class, 'source' => Source::class, 'lifecycle' => Lifecycle::class,
            'last_activity_at' => 'immutable_datetime', 'email_opt_in' => 'boolean', 'sms_opt_in' => 'boolean',
            'do_not_call' => 'boolean', 'created_at' => 'immutable_datetime', 'stage_changed_at' => 'immutable_datetime', 'sms_opt_in_at' => 'immutable_datetime', 'sms_opt_out_at' => 'immutable_datetime', 'email_opt_in_at' => 'immutable_datetime', 'closed_on' => 'immutable_date', 'owner_assigned_at' => 'immutable_datetime', 'in_pond_since' => 'immutable_datetime',
            'moved_on' => 'immutable_date', // LN4
        ];
    }

    /**
     * @return Attribute<string, never>
     */
    protected function name(): Attribute
    {
        return Attribute::get(fn (): string => trim($this->first_name.' '.$this->last_name) ?: (string) $this->company_name);
    }

    /**
     * @return BelongsToMany<Tag, $this>
     */
    public function tags(): BelongsToMany
    {
        return $this->belongsToMany(Tag::class, 'crm_contact_tag', 'contact_id', 'tag_id');
    }

    /**
     * @return BelongsToMany<Household, $this>
     */
    public function households(): BelongsToMany
    {
        return $this->belongsToMany(Household::class, 'crm_household_members', 'contact_id', 'household_id')->withPivot('role');
    }

    /** SX1: as ContactVisibility (an agent's own; owners and staff the company's; personal stays personal). */
    public static function viewable(Builder $query, User $user): Builder
    {
        return app(ContactVisibility::class)->apply($query, $user);
    }
}
