<?php

declare(strict_types=1);

namespace WPMCP\Tests\Free\RateLimit;

/**
 * Stands in front of the object cache for a test, the way a persistent cache
 * drop-in sits behind wp_cache_get(), wp_cache_add(), wp_cache_set() and
 * wp_cache_incr(). It records every call made on a rate limit counter, can
 * run something just before one of them (which is where another request
 * would get in on a real cache server), and can behave like the drop-ins
 * that do not do what a cache server does. Everything else goes to the
 * cache it wraps.
 *
 * A wrapper and not a subclass on purpose: core's in-memory add() calls its
 * own set(), and a hook inside that would be an interleaving a cache server
 * cannot have, since ADD is one operation there.
 */
final class Recording_Object_Cache
{
    /** add() as a cache server does it: stores only when the key is not there, and says which. */
    public const ADD_ATOMIC = 'atomic';

    /**
     * add() as some drop-ins do it: they look for the key only in the
     * request's own memory, so a key another request wrote is overwritten
     * and add() still answers true.
     */
    public const ADD_BLIND = 'blind';

    /** add() that stores nothing and answers false, as while WordPress has cache additions suspended. */
    public const ADD_NEVER = 'never';

    /** @var list<array{op: string, key: string, value: mixed, expire: int}> calls on counter keys, in order */
    public array $calls = [];

    /** One of the ADD_ constants. */
    public string $add = self::ADD_ATOMIC;

    /** When true the cache answers nothing and stores nothing, like a drop-in whose server is gone. */
    public bool $dead = false;

    /** @var (callable(string): bool)|null */
    private $when = null;

    /** @var (callable(): void)|null */
    private $then = null;

    public function __construct(private object $inner)
    {
    }

    /**
     * Runs $then once, just before the first counter call whose operation
     * $when accepts. Calls made from inside $then never trigger it again.
     *
     * @param callable(string): bool $when
     * @param callable(): void       $then
     */
    public function before(callable $when, callable $then): void
    {
        $this->when = $when;
        $this->then = $then;
    }

    /** @return list<string> the operations made on counter keys, in order */
    public function operations(): array
    {
        return array_column($this->calls, 'op');
    }

    /**
     * @param string $op
     * @return list<array{op: string, key: string, value: mixed, expire: int}> the recorded calls of one operation
     */
    public function calls_of(string $op): array
    {
        return array_values(array_filter($this->calls, static fn (array $call): bool => $op === $call['op']));
    }

    /**
     * @param int|string $key
     * @param mixed      $found
     * @return mixed
     */
    public function get($key, $group = 'default', $force = false, &$found = null)
    {
        $this->record('get', $key, $group, null, 0);
        if ($this->dead) {
            $found = false;

            return false;
        }

        return $this->inner->get($key, $group, $force, $found);
    }

    /**
     * @param int|string $key
     * @param mixed      $data
     */
    public function add($key, $data, $group = 'default', $expire = 0): bool
    {
        $this->record('add', $key, $group, $data, (int) $expire);
        if ($this->dead || self::ADD_NEVER === $this->add) {
            return false;
        }
        if (self::ADD_BLIND === $this->add) {
            $this->inner->set($key, $data, $group, $expire);

            return true;
        }

        return (bool) $this->inner->add($key, $data, $group, $expire);
    }

    /**
     * @param int|string $key
     * @param mixed      $data
     */
    public function set($key, $data, $group = 'default', $expire = 0): bool
    {
        $this->record('set', $key, $group, $data, (int) $expire);
        if ($this->dead) {
            return false;
        }

        return (bool) $this->inner->set($key, $data, $group, $expire);
    }

    /**
     * @param int|string $key
     * @return int|false
     */
    public function incr($key, $offset = 1, $group = 'default')
    {
        $this->record('incr', $key, $group, $offset, 0);
        if ($this->dead) {
            return false;
        }

        return $this->inner->incr($key, $offset, $group);
    }

    /**
     * @param array<int, mixed> $arguments
     * @return mixed
     */
    public function __call(string $method, array $arguments)
    {
        return $this->inner->{$method}(...$arguments);
    }

    /** @return mixed */
    public function __get(string $name)
    {
        return $this->inner->{$name};
    }

    /** @param mixed $value */
    public function __set(string $name, $value): void
    {
        $this->inner->{$name} = $value;
    }

    public function __isset(string $name): bool
    {
        return isset($this->inner->{$name});
    }

    /**
     * @param int|string $key
     * @param mixed      $value
     */
    private function record(string $op, $key, string $group, $value, int $expire): void
    {
        if ('transient' !== $group || 0 !== strpos((string) $key, 'wpmcp_rl_')) {
            return;
        }

        if (null !== $this->when && null !== $this->then && ( $this->when )($op)) {
            $then       = $this->then;
            $this->when = null;
            $this->then = null;
            $then();
        }

        $this->calls[] = [ 'op' => $op, 'key' => (string) $key, 'value' => $value, 'expire' => $expire ];
    }
}
