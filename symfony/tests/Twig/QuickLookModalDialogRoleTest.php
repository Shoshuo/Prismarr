<?php

namespace App\Tests\Twig;

use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

/**
 * The quick-look modal is opened by hand (qlOpen() in _quicklook.html.twig),
 * not through Bootstrap's Modal.show(), which is what normally adds
 * role="dialog". qlOpen() sets aria-modal="true", but assistive tech ignores
 * aria-modal on an element without a dialog role, so screen readers did not
 * announce the quick-look as a dialog. The shell must carry the role itself.
 */
final class QuickLookModalDialogRoleTest extends TestCase
{
    public function testModalShellIsADialog(): void
    {
        // The shell is static markup: a bare Twig environment renders it.
        $twig = new Environment(new FilesystemLoader(__DIR__ . '/../../templates'));
        $html = $twig->render('dashboard/_quicklook_modal.html.twig');

        $doc = new \DOMDocument();
        $doc->loadHTML($html, LIBXML_NOERROR);
        $modal = $doc->getElementById('ql-modal');

        self::assertNotNull($modal, '#ql-modal not found in the quick-look shell');
        self::assertSame('dialog', $modal->getAttribute('role'));
    }
}
