<?php

declare(strict_types=1);

namespace MonkeysLegion\Session;

use MonkeysLegion\Contracts\ResetInterface;
use MonkeysLegion\Session\Contracts\DataHandlerInterface;
use MonkeysLegion\Session\Contracts\SessionDriverInterface;
use MonkeysLegion\Session\Contracts\SessionInterface;
use MonkeysLegion\Session\Exceptions\SessionException;

class SessionManager implements SessionInterface, ResetInterface
{
    private ?string $sessionId = null;
    private ?SessionBag $bag = null;
    private bool $sessionStarted = false;
    private ?string $ipAddress = null;
    private ?string $userAgent = null;
    private string|int|null $userId = null;
    private DataHandlerInterface $dataHandler;

    private string $name;

    public function __construct(
        private readonly SessionDriverInterface $driver,
        ?DataHandlerInterface $dataHandler = null,
        string $sessionName = 'ml_session'
    ) {
        $this->dataHandler = $dataHandler ?: new NativeSerializer();
        $this->name = $sessionName;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public string $id {
        get => $this->sessionId ?: '';
        set(string $value) {
            if ($this->sessionStarted) {
                throw SessionException::alreadyStarted();
            }
            $this->sessionId = self::isValidId($value) ? $value : null;
        }
    }

    public bool $isStarted {
        get => $this->sessionStarted;
    }

    public static function isValidId(string $id): bool
    {
        return strlen($id) === 40 && preg_match('/\A[a-f0-9]{40}\z/', $id) === 1;
    }

    /**
     * Resume a stored session, or create a new one. Pass an empty string to ignore
     * any previously assigned ID (for example, for a request without a cookie).
     */
    public function start(?string $id = null): bool
    {
        if ($this->sessionStarted) {
            return true;
        }

        $candidate = $id ?? $this->sessionId;
        $this->sessionId = null;
        $data = null;

        if ($candidate !== null && self::isValidId($candidate)) {
            $this->acquireLock($candidate);
            try {
                $data = $this->driver->read($candidate);
            } finally {
                if ($data === null) {
                    $this->driver->unlock($candidate);
                }
            }
        }

        if ($data === null) {
            do {
                $sessionId = $this->generateId();
            } while ($sessionId === $candidate);
            $this->acquireLock($sessionId);
        } else {
            $sessionId = $candidate;
        }

        // Only publish an ID once it is locked and the bag is ready.
        try {
            if ($data !== null) {
                // Existing session
                try {
                    /** @var string $payloadRaw */
                    $payloadRaw = $data['payload'] ?? '';
                    /** @var array<string, mixed>|null $payload */
                    $payload = $this->dataHandler->restore($payloadRaw);
                    if ($payload === null) {
                        $payload = [];
                    }
                } catch (\Throwable) {
                    $payload = [];
                }
                
                /** @var string $flashRaw */
                $flashRaw = $data['flash_data'] ?? '[]';
                /** @var array<string, mixed> $flash */
                $flash = json_decode($flashRaw, true) ?: [];

                // Use existing values if not set during this process
                $this->ipAddress ??= $data['ip_address'] ?? null;
                $this->userAgent ??= $data['user_agent'] ?? null;
                $this->userId ??= $data['user_id'] ?? null;
            } else {
                // New session
                $payload = [];
                $flash = [];
            }

            $bag = new SessionBag($payload, $flash);
            if (!$bag->has('_token')) {
                $bag->put('_token', bin2hex(random_bytes(40)));
            }
        } catch (\Throwable $e) {
            $this->driver->unlock($sessionId);
            throw $e;
        }

        $this->bag = $bag;
        $this->sessionId = $sessionId;
        $this->sessionStarted = true;
        return true;
    }

    private function acquireLock(string $id): void
    {
        if (!$this->driver->lock($id)) {
            throw SessionException::driverFailed('lock', 'Could not acquire session lock');
        }
    }

    public function isStarted(): bool
    {
        return $this->sessionStarted;
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function save(): bool
    {
        if (!$this->sessionStarted || !$this->sessionId) {
            return false;
        }

        /** @var array<string, mixed> $attributes */
        $attributes = $this->bag?->all() ?? [];
        $payload = $this->dataHandler->prepare($attributes);

        $metadata = [
            'ip_address' => $this->ipAddress,
            'user_agent' => $this->userAgent,
            'user_id'    => $this->userId,
            'flash_data' => json_encode($this->bag?->getNewFlash() ?? []),
        ];

        // Write
        $this->driver->write($this->sessionId, $payload, $metadata);

        // Unlock
        if (!$this->driver->unlock($this->sessionId)) {
            throw SessionException::driverFailed('unlock', 'Could not release the saved session lock');
        }

        $this->sessionStarted = false;
        $this->bag = null;
        $this->ipAddress = null;
        $this->userAgent = null;
        $this->userId = null;
        return true;
    }

    /** Discard any unsaved request state and release an active lock. */
    public function reset(): void
    {
        $lockedId = $this->sessionStarted ? $this->sessionId : null;
        $this->sessionId = null;
        $this->sessionStarted = false;
        $this->bag = null;
        $this->ipAddress = null;
        $this->userAgent = null;
        $this->userId = null;

        if ($lockedId !== null && !$this->driver->unlock($lockedId)) {
            throw SessionException::driverFailed('unlock', 'Could not release the request session lock');
        }
    }

    public function regenerate(bool $destroy = false): bool
    {
        if (!$this->sessionStarted) {
            return false;
        }

        $oldId = $this->sessionId;

        // Generate new ID
        $newId = $this->generateId();

        // If destroy is true, we delete the old session data completely
        if ($destroy) {
            $this->driver->destroy($oldId);
        } else {
            $this->driver->unlock($oldId);
        }

        // The old lock is no longer ours. Do not publish a new ID until its lock is held.
        $this->sessionId = null;
        if (!$this->driver->lock($newId)) {
            $this->reset();
            throw SessionException::driverFailed('lock', 'Could not acquire lock for regenerated session');
        }
        $this->sessionId = $newId;

        return true;
    }

    public function invalidate(): bool
    {
        if (!$this->sessionStarted) {
            $this->start();
        }

        $this->bag?->flush();
        return $this->regenerate(true);
    }

    private function generateId(): string
    {
        return bin2hex(random_bytes(20));
    }

    // -- Proxy methods to Bag for easier usage --

    public function get(string $key, mixed $default = null): mixed
    {
        if (!$this->sessionStarted) { $this->start(); }
        return $this->bag?->get($key, $default);
    }

    public function set(string $key, mixed $value): void
    {
        if (!$this->sessionStarted) { $this->start(); }
        $this->bag?->put($key, $value);
    }

    public function has(string $key): bool
    {
        if (!$this->sessionStarted) { $this->start(); }
        return $this->bag?->has($key) ?? false;
    }

    public function forget(string $key): void
    {
        if (!$this->sessionStarted) { $this->start(); }
        $this->bag?->forget($key);
    }

    public function pull(string $key, mixed $default = null): mixed
    {
        if (!$this->sessionStarted) { $this->start(); }
        $value = $this->get($key, $default);
        $this->forget($key);
        return $value;
    }

    public function flash(string $key, mixed $value): void
    {
        if (!$this->sessionStarted) { $this->start(); }
        $this->bag?->flash($key, $value);
    }

    public function getFlash(string $key, mixed $default = null): mixed
    {
        if (!$this->sessionStarted) { $this->start(); }
        return $this->bag?->getFlash($key, $default);
    }

    public function reflash(): void
    {
        if (!$this->sessionStarted) { $this->start(); }
        $this->bag?->reflash();
    }

    public function keep(string ...$keys): void
    {
        if (!$this->sessionStarted) { $this->start(); }
        $this->bag?->keep($keys);
    }

    public function now(string $key, mixed $value): void
    {
        if (!$this->sessionStarted) { $this->start(); }
        $this->bag?->flash($key, $value);
    }

    public function all(): array
    {
        if (!$this->sessionStarted) { $this->start(); }
        return $this->bag?->all() ?? [];
    }

    public function token(): string
    {
        return (string) $this->get('_token', '');
    }

    public function regenerateToken(): void
    {
        $this->set('_token', bin2hex(random_bytes(40)));
    }

    // -- For Middleware / External usage --

    public function setRequestInfo(?string $ip, ?string $userAgent): void
    {
        $this->ipAddress = $ip;
        $this->userAgent = $userAgent;
    }

    public function setIpAddress(?string $ip): void
    {
        $this->ipAddress = $ip;
    }

    public function setUserAgent(?string $userAgent): void
    {
        $this->userAgent = $userAgent;
    }

    public function setUserId(string|int|null $userId): void
    {
        $this->userId = $userId;
    }
}
