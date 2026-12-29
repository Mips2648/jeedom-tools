<?php

require_once __DIR__ . '/stubs/translate.php';

use PHPUnit\Framework\TestCase;

class EqLogicTraitTest extends TestCase {

    // tests on GetCommandsFileContent
    public function testGetCommandsFileContent() {
        $trait = new class {
            use Mips\JeedomTools\EqLogicTrait {
                getCommandsFileContent as public; // make the method public
            }
        };

        // $trait = $this->getMockForTrait(MipsEqLogicTrait::class);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage("Fichier de configuration non trouvé : tests/unit/commands.json");
        $trait::getCommandsFileContent('tests/unit/commands.json');
    }
}
