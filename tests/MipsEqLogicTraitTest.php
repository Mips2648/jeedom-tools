<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../src/MipsEqLogicTrait.php';

class MipsEqLogicTraitTest extends TestCase {

    // tests on GetCommandsFileContent
    public function testGetCommandsFileContent() {
        $trait = new class {
            use MipsEqLogicTrait {
                getCommandsFileContent as public; // make the method public
            }
        };

        // $trait = $this->getMockForTrait(MipsEqLogicTrait::class);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage("Fichier de configuration non trouvé:tests/unit/commands.json");
        $trait::getCommandsFileContent('tests/unit/commands.json');
    }
}
