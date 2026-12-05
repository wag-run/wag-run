<?php

namespace Tests\Unit;

use App\Engine\Plugins\NpmRange;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

class NpmRangeTest extends TestCase
{
    private const VERSIONS = ['0.1.0', '0.1.4', '0.2.0', '1.0.0', '1.2.3', '1.9.0', '2.0.0-beta.1', '2.0.0'];

    #[TestWith(['^1.0', '1.9.0'])]
    #[TestWith(['^0.1', '0.1.4'])]
    #[TestWith(['~1.2', '1.2.3'])]
    #[TestWith(['1.x', '1.9.0'])]
    #[TestWith(['1', '1.9.0'])]
    #[TestWith(['>=1.2.3', '2.0.0'])]
    #[TestWith(['1.2.3', '1.2.3'])]
    #[TestWith(['2.0.0-beta.1', '2.0.0-beta.1'])]
    #[TestWith(['^3', null])]
    #[TestWith(['nonsense', null])]
    public function test_picks_the_newest_version_the_range_allows(string $range, ?string $expected): void
    {
        $this->assertSame($expected, NpmRange::best($range, self::VERSIONS));
    }
}
