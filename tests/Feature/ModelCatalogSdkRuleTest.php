<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use NeuroMomentum\Plexus\Engine\ModelCatalog;
use NeuroMomentum\Plexus\Tests\TestCase;

/** The SDK's rule of a model's temperature, held to the table of cases the dashboard's twin reads too. */
class ModelCatalogSdkRuleTest extends TestCase
{
    // Fails without: ModelCatalog::byTheSdk() and SDK_SENDS answering the table both languages read.
    public function test_whether_the_sdk_decides_and_how_high_is_the_table_of_cases(): void
    {
        $cases = json_decode((string) file_get_contents(__DIR__.'/../fixtures/forms/sdk-rule.json'), true);
        // No catalog of its own and no rows, so a model with no provider is read by its id alone.
        $catalog = (new ModelCatalog([]))->over([]);

        foreach ($cases as $case) {
            $this->assertSame($case['decides'], $catalog->byTheSdk($case['model'], $case['provider']), json_encode($case));
            if ($case['decides']) {
                $this->assertSame($case['highest'] === 1, preg_match(ModelCatalog::SDK_SENDS, $case['model']) === 1, json_encode($case));
            }
        }
    }
}
