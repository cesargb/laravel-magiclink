<?php

namespace MagicLink;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Routing\Redirector;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use MagicLink\Actions\ActionAbstract;
use MagicLink\Events\MagicLinkWasCreated;
use MagicLink\Events\MagicLinkWasDeleted;
use MagicLink\Events\MagicLinkWasVisited;
use MagicLink\Exceptions\LegacyActionFormatException;
use MagicLink\Security\Serializable\ActionSerializable;

/**
 * @property string $token
 * @property Carbon|null $available_at
 * @property int|null $max_visits
 * @property int|null $num_visits
 * @property ActionAbstract $action
 * @property-read string $url
 * @property int|string $access_code
 */
class MagicLink extends Model
{
    use AccessCode;
    use MassPrunable;

    public function getAccessCode()
    {
        return $this->access_code ?? null;
    }

    public function getMagikLinkId()
    {
        return $this->getKey();
    }

    public $incrementing = false;

    protected $keyType = 'string';

    protected static function boot()
    {
        parent::boot();

        static::creating(function ($model) {
            $model->id = Str::uuid();
        });
    }

    protected static function getTokenLength()
    {
        return config('magiclink.token.length', 64) <= 255
            ? config('magiclink.token.length', 64)
            : 255;
    }

    /**
     * Scope a query to only include expired magic links.
     *
     * @param  Builder  $query
     * @return Builder
     */
    public function scopeExpired($query)
    {
        return $query->where(function ($query) {
            $query
                ->where('available_at', '<', Carbon::now())
                ->orWhere(function ($query) {
                    $query
                        ->whereNotNull('max_visits')
                        ->whereColumn('max_visits', '<=', 'num_visits');
                });
        });
    }

    /**
     * Get the prunable model query.
     *
     * @return Builder
     */
    public function prunable()
    {
        return static::expired();
    }

    public function getActionAttribute($value)
    {
        try {
            return ActionSerializable::unserialize($value);
        } catch (\Exception $e) {
            throw LegacyActionFormatException::detected($e);
        }
    }

    public function setActionAttribute($value)
    {
        if (! $value instanceof ActionAbstract) {
            throw new \InvalidArgumentException('Only ActionAbstract instances can be stored as actions.');
        }

        $this->attributes['action'] = ActionSerializable::serialize($value);
    }

    public function baseUrl(?string $baseUrl): self
    {
        $this->attributes['base_url'] = rtrim($baseUrl, '/').'/';

        return $this;
    }

    public function getUrlAttribute(): string
    {
        $baseUrl = rtrim($this->attributes['base_url'] ?? '', '/').'/'; // Use the stored base_url or an empty string

        return url(sprintf(
            '%s%s/%s%s%s',
            $baseUrl,
            config('magiclink.url.validate_path', 'magiclink'),
            $this->id,
            urlencode(':'),
            $this->token
        ));
    }

    /**
     * Create MagicLink.
     *
     * @return self
     */
    public static function create(ActionAbstract $action, ?int $lifetime = 4320, ?int $numMaxVisits = null)
    {
        if (config('magiclink.delete_expired_when_created', true)) {
            static::deleteMagicLinkExpired();
        }

        $magiclink = new static;

        $magiclink->token = Str::random(static::getTokenLength());
        $magiclink->available_at = $lifetime
                                    ? Carbon::now()->addMinutes($lifetime)
                                    : null;
        $magiclink->max_visits = $numMaxVisits;
        $magiclink->action = $action;

        $magiclink->save();

        $magiclink->action = $action->setMagicLinkId($magiclink->id);

        $magiclink->save();

        Event::dispatch(new MagicLinkWasCreated($magiclink));

        return $magiclink;
    }

    /**
     * Protect the Action with an access code.
     */
    public function protectWithAccessCode(string $accessCode): self
    {
        $this->access_code = Hash::make($accessCode);

        $this->save();

        return $this;
    }

    /**
     * Execute Action.
     *
     * @return Redirector|RedirectResponse
     */
    public function run()
    {
        return $this->action->run();
    }

    /**
     * Call when magiclink has been visited.
     *
     * @return bool
     */
    public function visited()
    {
        if ($this->max_visits !== null) {
            $affected = static::whereKey($this->getKey())
                ->whereColumn('num_visits', '<', 'max_visits')
                ->increment('num_visits');

            if ($affected === 0) {
                return false;
            }

            $this->num_visits++;
            $this->syncOriginalAttribute('num_visits');
        } else {
            try {
                $this->increment('num_visits');
            } catch (QueryException) {
                // catch exception if fails to increment num_visits
            }
        }

        Event::dispatch(new MagicLinkWasVisited($this));

        return true;
    }

    /**
     * Get valid MagicLink by token.
     *
     * @param  string  $token
     * @return MagicLink|null
     */
    public static function getValidMagicLinkByToken($token)
    {
        [$tokenId, $tokenSecret] = explode(':', "{$token}:");

        if (empty($tokenSecret) || ! Str::isUuid($tokenId)) {
            return null;
        }

        return static::where('id', $tokenId)
            ->where('token', $tokenSecret)
            ->where(function ($query) {
                $query
                    ->whereNull('available_at')
                    ->orWhere('available_at', '>=', Carbon::now());
            })
            ->where(function ($query) {
                $query
                    ->whereNull('max_visits')
                    ->orWhereColumn('max_visits', '>', 'num_visits');
            })
            ->first();
    }

    /**
     * Get MagicLink by token.
     *
     * @deprecated This does not check expiration or visit limits. Use getValidMagicLinkByToken()
     *             unless you intend to bypass those checks yourself.
     *
     * @param  string  $token
     * @return MagicLink|null
     */
    public static function getMagicLinkByToken($token)
    {
        [$tokenId, $tokenSecret] = explode(':', "{$token}:");

        if (empty($tokenSecret) || ! Str::isUuid($tokenId)) {
            return null;
        }

        return static::where('id', $tokenId)
            ->where('token', $tokenSecret)
            ->first();
    }

    /**
     * Delete MagicLink was expired.
     *
     * @return void
     */
    public static function deleteMagicLinkExpired(bool $massive = false)
    {
        $query = MagicLink::expired();

        if ($massive) {
            $query->delete();

            return;
        }

        $query->get()->each(function (MagicLink $magiclink) {
            $magiclink->delete();

            event(new MagicLinkWasDeleted($magiclink));
        });
    }

    /**
     * Delete all MagicLink
     *
     * @return void
     */
    public static function deleteAllMagicLink()
    {
        static::truncate();
    }
}
