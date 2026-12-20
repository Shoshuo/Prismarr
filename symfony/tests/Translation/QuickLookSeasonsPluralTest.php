<?php

namespace App\Tests\Translation;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * The quick-look meta line said "1 seasons": dashboard.quicklook.seasons was
 * a plain '{count} seasons'. It is an ICU plural in every catalog now.
 */
final class QuickLookSeasonsPluralTest extends TestCase
{
    private function message(string $locale): string
    {
        $path = dirname(__DIR__, 2) . '/translations/messages+intl-icu.' . $locale . '.yaml';
        $catalog = Yaml::parseFile($path);

        return (string) $catalog['dashboard']['quicklook']['seasons'];
    }

    public function testEnglishSingularAndPlural(): void
    {
        $message = $this->message('en');

        $this->assertSame('1 season', \MessageFormatter::formatMessage('en', $message, ['count' => 1]));
        $this->assertSame('3 seasons', \MessageFormatter::formatMessage('en', $message, ['count' => 3]));
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function catalogs(): iterable
    {
        yield 'en' => ['en', '# season', '# seasons'];
        yield 'fr' => ['fr', '# saison', '# saisons'];
        yield 'it' => ['it', '# stagione', '# stagioni'];
    }

    #[DataProvider('catalogs')]
    public function testEveryCatalogUsesAnIcuPlural(string $locale, string $one, string $other): void
    {
        $this->assertSame(
            '{count, plural, one {' . $one . '} other {' . $other . '}}',
            $this->message($locale),
        );
    }
}
