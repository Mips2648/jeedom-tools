<?php

require_once __DIR__ . '/stubs/translate.php';

use PHPUnit\Framework\TestCase;

use function Mips\JeedomTools\__;

class TranslationTest extends TestCase {

    /** Language used only by these tests, so that its file never clashes with a real translation file. */
    private const LANGUAGE = 'zz_ZZ';

    private string $i18nDir;
    private bool $createdDir = false;

    protected function setUp(): void {
        $this->i18nDir = dirname(__DIR__) . '/i18n';
        if (!is_dir($this->i18nDir)) {
            mkdir($this->i18nDir);
            $this->createdDir = true;
        }
        file_put_contents($this->i18nDir . '/' . self::LANGUAGE . '.json', json_encode([
            'src/BaseDaemonTrait.php' => [
                'Impossible de lancer le démon, consultez le log' => 'Unable to start the daemon, see the log',
                'Texte vide' => '',
            ],
        ]));
    }

    protected function tearDown(): void {
        translate::$language = 'fr_FR';
        @unlink($this->i18nDir . '/' . self::LANGUAGE . '.json');
        if ($this->createdDir) {
            @rmdir($this->i18nDir);
        }
    }

    private static function libraryFile(string $relativePath): string {
        return dirname(__DIR__) . '/' . $relativePath;
    }

    public function testFrenchReturnsTheText() {
        translate::$language = 'fr_FR';
        $this->assertSame(
            'Impossible de lancer le démon, consultez le log',
            __('Impossible de lancer le démon, consultez le log', self::libraryFile('src/BaseDaemonTrait.php'))
        );
    }

    public function testTranslationIsFoundWithTheKeyRelativeToTheLibrary() {
        translate::$language = self::LANGUAGE;
        $this->assertSame(
            'Unable to start the daemon, see the log',
            __('Impossible de lancer le démon, consultez le log', self::libraryFile('src/BaseDaemonTrait.php'))
        );
    }

    public function testWindowsSeparatorsGiveTheSameKey() {
        translate::$language = self::LANGUAGE;
        $this->assertSame(
            'Unable to start the daemon, see the log',
            __('Impossible de lancer le démon, consultez le log', str_replace('/', '\\', self::libraryFile('src/BaseDaemonTrait.php')))
        );
    }

    /** The traits can be loaded from the copy of the library of another plugin than the one __() comes from. */
    public function testTraitOfAnotherCopyOfTheLibraryIsTranslated() {
        translate::$language = self::LANGUAGE;
        $this->assertSame(
            'Unable to start the daemon, see the log',
            __('Impossible de lancer le démon, consultez le log', '/src/plugins/other/vendor/mips/jeedom-tools/src/BaseDaemonTrait.php')
        );
    }

    public function testMissingTranslationReturnsTheText() {
        translate::$language = self::LANGUAGE;
        $this->assertSame('Autre texte', __('Autre texte', self::libraryFile('src/BaseDaemonTrait.php')));
    }

    public function testEmptyTranslationReturnsTheText() {
        translate::$language = self::LANGUAGE;
        $this->assertSame('Texte vide', __('Texte vide', self::libraryFile('src/BaseDaemonTrait.php')));
    }

    public function testTextOfAnotherFileIsNotTranslated() {
        translate::$language = self::LANGUAGE;
        $this->assertSame(
            'Impossible de lancer le démon, consultez le log',
            __('Impossible de lancer le démon, consultez le log', self::libraryFile('src/EqLogicTrait.php'))
        );
    }

    public function testMissingLanguageFileReturnsTheText() {
        translate::$language = 'yy_YY';
        $this->assertSame('Démon injoignable :', __('Démon injoignable :', self::libraryFile('src/UnixSocketDaemonTrait.php')));
    }
}
