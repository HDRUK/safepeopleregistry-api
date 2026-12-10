<?php

namespace Tests\Unit;

use App\Services\Declarations\DeclarationSeal;
use Tests\TestCase;

class DeclarationSealTest extends TestCase
{
    private function payload(): array
    {
        return [
            'signature_id' => 7,
            'signed_name' => 'Jane Doe',
            'signed_at' => '2026-03-12T10:00:00+00:00',
            'evidence' => ['ip_address' => '192.0.2.1', 'user_agent' => 'Example/1.0'],
        ];
    }

    public function test_a_seal_verifies_regardless_of_key_order(): void
    {
        config(['speedi.system.declaration_seal_key' => 'test-seal-key']);
        $seal = new DeclarationSeal();

        $reordered = array_reverse($this->payload(), true);
        $reordered['evidence'] = array_reverse($reordered['evidence'], true);

        $this->assertTrue($seal->verify($reordered, $seal->seal($this->payload())));
    }

    public function test_any_change_to_the_evidence_breaks_the_seal(): void
    {
        config(['speedi.system.declaration_seal_key' => 'test-seal-key']);
        $seal = new DeclarationSeal();
        $original = $seal->seal($this->payload());

        foreach ([
            ['signed_name' => 'Jane Doe '],
            ['signed_at' => '2026-03-12T10:00:01+00:00'],
            ['evidence' => ['ip_address' => '192.0.2.2', 'user_agent' => 'Example/1.0']],
            ['signature_id' => '7'],
        ] as $change) {
            $this->assertFalse($seal->verify(array_merge($this->payload(), $change), $original), json_encode($change));
        }
    }

    public function test_a_seal_made_with_a_different_key_does_not_verify(): void
    {
        config(['speedi.system.declaration_seal_key' => 'key-one']);
        $sealed = (new DeclarationSeal())->seal($this->payload());

        config(['speedi.system.declaration_seal_key' => 'key-two']);
        $this->assertFalse((new DeclarationSeal())->verify($this->payload(), $sealed));
    }

    public function test_it_falls_back_to_the_app_key_when_no_seal_key_is_set(): void
    {
        config(['speedi.system.declaration_seal_key' => null]);
        $seal = new DeclarationSeal();

        $this->assertTrue($seal->verify($this->payload(), $seal->seal($this->payload())));
    }
}
