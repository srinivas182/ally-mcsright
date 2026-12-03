<?php

declare(strict_types=1);

namespace Modules\AI\Models;

use Illuminate\Database\Eloquent\Model;
use Modules\Core\Support\Connections;
use Modules\Core\Tenancy\Concerns\BelongsToTenant;

/**
 * A thumbs up or down on an AI answer (AI-2).
 *
 * @property string $feature_key
 * @property bool $helpful
 */
final class AiAnswerFeedback extends Model
{
    use BelongsToTenant;

    public const UPDATED_AT = null;

    protected $table = 'ai_answer_feedback';

    protected $guarded = [];

    public function getConnectionName(): ?string
    {
        return Connections::cell() ?? parent::getConnectionName();
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['helpful' => 'boolean'];
    }
}
