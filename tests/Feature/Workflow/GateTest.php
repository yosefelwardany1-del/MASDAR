<?php

namespace Tests\Feature\Workflow;

use App\Services\Workflow\GateResult;
use App\Support\Text;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\ViewErrorBag;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** Spec §5.10 (S7): a gate lists what is missing; blocks stop the step, warnings ask to look. */
class GateTest extends TestCase
{
    private function gate(): GateResult
    {
        return GateResult::for(Text::of('Before confirming'))
            ->blockIf(true, Text::of('Attach the shipping marks.'), '/fix-marks')
            ->warnIf(true, Text::of('Check the certificate.'))
            ->blockIf(false, Text::of('Never shown.'));
    }

    public function test_blocks_refuse_with_the_list_and_warnings_pass_once_seen(): void
    {
        $gate = $this->gate();
        $this->assertFalse($gate->passes());
        $this->assertCount(1, $gate->blocking());
        $this->assertCount(1, $gate->warnings());

        try {
            $gate->assert();
            $this->fail('A blocking item must refuse.');
        } catch (ValidationException $e) {
            $this->assertSame(['Attach the shipping marks.'], $e->errors()['gate']);
        }

        $warnOnly = GateResult::for(Text::of('Before confirming'))->warnIf(true, Text::of('Check the certificate.'));
        $warnOnly->assert(warningsSeen: true);
        $this->expectException(ValidationException::class);
        $warnOnly->assert(warningsSeen: false);
    }

    public function test_a_check_s7_allows_either_way_follows_its_switch(): void
    {
        $blocking = GateResult::for(Text::of('Before confirming'))->checkIf(true, true, Text::of('Check the certificate.'));
        $warning = GateResult::for(Text::of('Before confirming'))->checkIf(true, false, Text::of('Check the certificate.'));
        $this->assertFalse($blocking->passes());
        $this->assertTrue($warning->passes());
    }

    public function test_the_list_shows_each_item_with_its_link_in_the_readers_language(): void
    {
        view()->share('errors', new ViewErrorBag);
        app()->setLocale('ar');
        $html = Blade::render('<x-gate :result="$gate" go-on="confirm" />', ['gate' => $this->gate()]);

        $this->assertStringContainsString(__('Attach the shipping marks.'), $html);
        $this->assertStringContainsString('href="/fix-marks"', $html);
        $this->assertStringContainsString('app-gate--blocked', $html);
        $this->assertStringNotContainsString('warnings_seen', $html, 'No "go on anyway" while something blocks.');

        $clear = Blade::render('<x-gate :result="$gate" />', ['gate' => GateResult::for(Text::of('Before confirming'))]);
        $this->assertStringContainsString(__('nothing is missing'), $clear);
    }
}
