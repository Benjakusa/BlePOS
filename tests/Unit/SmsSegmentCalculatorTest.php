<?php

namespace Tests\Unit;

use App\Services\SmsSegmentCalculator;
use PHPUnit\Framework\TestCase;

class SmsSegmentCalculatorTest extends TestCase
{
    public function test_it_counts_gsm_and_unicode_segments_according_to_multipart_limits(): void
    {
        $calculator = new SmsSegmentCalculator;

        $this->assertSame(1, $calculator->count(str_repeat('a', 160)));
        $this->assertSame(2, $calculator->count(str_repeat('a', 161)));
        $this->assertSame(1, $calculator->count(str_repeat('^', 80)));
        $this->assertSame(2, $calculator->count(str_repeat('^', 81)));
        $this->assertSame(1, $calculator->count(str_repeat('😊', 35)));
        $this->assertSame(2, $calculator->count(str_repeat('😊', 36)));
    }
}
