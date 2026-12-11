<?php

namespace Tests\Feature;

use App\Http\Traits\HmacSigning;
use App\Models\Custodian;
use App\Models\Registry;
use KeycloakGuard\ActingAsKeycloakUser;
use Tests\TestCase;
use Tests\Traits\Authorisation;

class QueryAllUsersTest extends TestCase
{
    use ActingAsKeycloakUser;
    use Authorisation;
    use HmacSigning;

    public const TEST_URL = '/api/v1/query/users';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withUsers();
    }

    public function test_users_array_is_not_empty_when_validly_called_by_a_custodian(): void
    {
        $custodian = Custodian::where('id', 1)->first();

        $registry = Registry::where('id', $this->user->registry_id)->first();

        $payload = [
            'ident' => $registry->digi_ident,
        ];

        $response = $this->actingAsKeycloakUser($this->user, $this->getMockedKeycloakPayload())
            ->json(
                'POST',
                self::TEST_URL,
                $payload,
                [
                    'x-client-id' => $custodian->client_id,
                    'x-signature' => $this->generateSignature(json_encode($payload), $custodian->unique_identifier),
                ]
            );

        $response->assertStatus(200);
        $content = $response->decodeResponseJson()['data'];

        $this->assertNotEmpty($content['users']);
    }

    public function test_users_array_has_the_expected_structure(): void
    {
        $custodian = Custodian::where('id', 1)->first();

        $registry = Registry::where('id', $this->user->registry_id)->first();

        $payload = [
            'ident' => $registry->digi_ident,
        ];

        $response = $this->actingAsKeycloakUser($this->user, $this->getMockedKeycloakPayload())
            ->json(
                'POST',
                self::TEST_URL,
                $payload,
                [
                    'x-client-id' => $custodian->client_id,
                    'x-signature' => $this->generateSignature(json_encode($payload), $custodian->unique_identifier),
                ]
            );
        $response->assertStatus(200);

        $response->assertJsonStructure([
            'message',
            'data' => [
                'users' => [
                    '*' => [
                        'name',
                        'email',
                        'orcid',
                        'identity_success',
                        'trainings',
                        'affiliations',
                        'projects',
                        'accreditations',
                    ],
                ],
            ],
        ]);
    }
}
