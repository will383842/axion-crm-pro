<?php

/** La France compte 101 départements : une collecte doit pouvoir les prendre tous, et pas une zone de plus. */

use App\Http\Requests\StoreScrapingCampaignRequest;
use App\Http\Requests\UpdateScrapingCampaignRequest;
use Illuminate\Support\Facades\Validator;
use Tests\TestCase;

uses(TestCase::class);

test('101 départements passent, 102 sont refusés, à la création comme à la modification', function () {
    $zones = fn (int $n): array => array_map(fn (int $i): array => ['type' => 'department', 'code' => (string) $i], range(1, $n));

    foreach ([new StoreScrapingCampaignRequest, new UpdateScrapingCampaignRequest] as $demande) {
        $regle = ['zones' => $demande->rules()['zones']];
        expect(Validator::make(['zones' => $zones(101)], $regle)->passes())->toBeTrue()
            ->and(Validator::make(['zones' => $zones(102)], $regle)->passes())->toBeFalse();
    }
});
