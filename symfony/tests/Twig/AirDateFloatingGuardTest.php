<?php

namespace App\Tests\Twig;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Sonarr's airDate is a broadcast DAY that SonarrClient anchors at midnight
 * UTC. Converting it to the display timezone moves it to the previous day for
 * every negative-offset user, so the episode tables must format it as a
 * floating date (`prismarr_date(true)`), never through the timezone-converting
 * filters.
 */
class AirDateFloatingGuardTest extends TestCase
{
    private const TEMPLATE_ROOT = __DIR__ . '/../../templates/';

    /** @return iterable<string, array{string}> */
    public static function episodeTables(): iterable
    {
        yield 'series season list' => ['media/series.html.twig'];
        yield 'missing episodes'   => ['media/series_missing.html.twig'];
        yield 'cutoff unmet'       => ['media/series_cutoff.html.twig'];
    }

    #[DataProvider('episodeTables')]
    public function testAirDateIsFormattedAsAFloatingDay(string $template): void
    {
        $src = (string) file_get_contents(self::TEMPLATE_ROOT . $template);

        self::assertStringContainsString('ep.airDate|prismarr_date(true)', $src, $template);
        self::assertDoesNotMatchRegularExpression('/ep\.airDate\|prismarr_(datetime|time)\b/', $src, $template);
        self::assertDoesNotMatchRegularExpression('/ep\.airDate\)?\|prismarr_date(?!\(true\))/', $src, $template);
        self::assertDoesNotMatchRegularExpression("/ep\\.airDate\\|date\\('D',\\s*display_pref/", $src, $template);
    }
}
