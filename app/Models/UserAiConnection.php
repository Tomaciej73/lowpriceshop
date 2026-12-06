<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int $user_id
 * @property string $kind
 * @property string $revision
 * @property array $credentials
 */
class UserAiConnection extends Model
{
    public const string API_KEY = 'api-key';

    public const string CHATGPT_PLAN = 'chatgpt-plan';

    public const string CHATGPT_TRANSFER_KEY = 'chatgpt-transfer-key';

    public const string GEMINI_OAUTH = 'gemini-oauth';

    public const string CLAUDE_OAUTH = 'claude-oauth';

    public const string OFF = 'off';

    protected $fillable = ['kind', 'revision', 'credentials'];

    protected $hidden = ['credentials'];

    protected function casts(): array
    {
        return ['credentials' => 'encrypted:array'];
    }
}
