<?php

namespace App\Models;

use App\Services\Google\GoogleOAuth;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Tài khoản Google đã kết nối của một người dùng. Token mã hoá, không bao giờ serialize ra ngoài. */
class GoogleAccount extends Model
{
    protected $primaryKey = 'user_id';

    public $incrementing = false;

    protected $keyType = 'string';

    public $timestamps = false;

    protected $fillable = ['user_id', 'google_email', 'access_token', 'refresh_token', 'expires_at', 'scopes',
        'connected_at', 'last_used_at', 'last_error'];

    protected $hidden = ['access_token', 'refresh_token'];

    protected function casts(): array
    {
        return [
            'access_token' => 'encrypted',
            'refresh_token' => 'encrypted',
            'expires_at' => 'datetime',
            'connected_at' => 'datetime',
            'last_used_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function grantedScopes(): array
    {
        return array_values(array_filter(explode(' ', (string) $this->scopes)));
    }

    public function can(string $feature): bool
    {
        $need = GoogleOAuth::FEATURES[$feature] ?? null;

        return $need !== null && in_array($need, $this->grantedScopes(), true);
    }
}
