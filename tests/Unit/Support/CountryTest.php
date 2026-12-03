<?php

namespace Tests\Unit\Support;

use App\Support\Country;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class CountryTest extends TestCase
{
    #[Test]
    public function to_alpha_2_converts_the_platform_alpha_3_code()
    {
        $this->assertSame('de', Country::toAlpha2('DEU'));
        $this->assertSame('at', Country::toAlpha2(' aut '));
    }

    #[Test]
    public function to_alpha_2_passes_a_valid_alpha_2_code_through()
    {
        $this->assertSame('CH', Country::toAlpha2('ch'));
    }

    #[Test]
    public function to_alpha_2_drops_anything_that_is_not_a_country()
    {
        $this->assertNull(Country::toAlpha2('ZZZ'));
        $this->assertNull(Country::toAlpha2('Deutschland'));
        $this->assertNull(Country::toAlpha2(''));
        $this->assertNull(Country::toAlpha2(null));
    }
}
