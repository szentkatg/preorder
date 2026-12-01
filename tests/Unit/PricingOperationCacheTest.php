<?php

namespace Tests\Unit;

use App\Services\Pricing\PricingOperationCache;
use DomainException;
use PHPUnit\Framework\TestCase;

class PricingOperationCacheTest extends TestCase
{
    public function test_memoization_is_limited_to_one_operation_and_nested_calls_restore_the_outer_scope(): void
    {
        $cache = new PricingOperationCache;
        $reads = 0;
        $read = function () use (&$reads) {
            return ++$reads;
        };
        $this->assertSame(1, $cache->remember('key', $read));
        $this->assertSame(2, $cache->remember('key', $read));
        $cache->run(function () use ($cache, $read): void {
            $this->assertSame(3, $cache->remember('key', $read));
            $this->assertSame(3, $cache->remember('key', $read));
            $cache->run(function () use ($cache, $read): void {
                $this->assertSame(4, $cache->remember('key', $read));
            });
            $this->assertSame(3, $cache->remember('key', $read));
        });
        $this->assertSame(5, $cache->remember('key', $read));
        $cache->run(function () use ($cache, $read): void {
            $this->assertSame(6, $cache->remember('key', $read));
        });
    }

    public function test_failed_operation_cannot_leave_cached_values_for_a_later_save(): void
    {
        $cache = new PricingOperationCache;
        try {
            $cache->run(function () use ($cache): void {
                $cache->remember('parameter', fn () => 4.7);
                throw new DomainException('Invalid calculation');
            });
        } catch (DomainException) {
            $this->assertSame(5, $cache->remember('parameter', fn () => 5));
        }
    }
}
