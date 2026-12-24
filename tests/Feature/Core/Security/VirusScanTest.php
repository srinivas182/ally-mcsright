<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Route;
use Modules\Core\Security\Uploads\VirusScanner;

/* SEC1: every uploaded file is checked for viruses before any page sees it. */

beforeEach(function (): void {
    $this->tenant = $this->onTenantHost('acme');
    $this->owner = User::factory()->owner()->withoutTwoFactor()->create();
    Route::middleware('web')->post('/_upload-check', fn () => back()->with('status', 'saved'));
});

/** A scanner that answers like clamd, without one running. */
function fakeScanner(string $result, ?string $signature = null): void
{
    config(['core.virus_scan.driver' => 'clamav']);
    app()->instance(VirusScanner::class, new class($result, $signature) extends VirusScanner
    {
        public function __construct(private string $result, private ?string $signature) {}

        public function enabled(): bool
        {
            return true;
        }

        public function scan(string $path): array
        {
            return ['result' => $this->result, 'signature' => $this->signature];
        }
    });
}

it('refuses an infected upload with plain words, before the page sees it', function (): void {
    fakeScanner(VirusScanner::INFECTED, 'Eicar-Test-Signature');

    $this->actingAs($this->owner)->post('/_upload-check', ['photo' => UploadedFile::fake()->image('me.jpg')])
        ->assertSessionHasErrors(['photo' => 'This file has a virus or other harmful content, so it wasn’t uploaded. Please check the file and try again.']);
    $this->actingAs($this->owner)->postJson('/_upload-check', ['photo' => UploadedFile::fake()->image('me.jpg')])
        ->assertStatus(422)->assertJsonValidationErrors('photo');
});

it('holds uploads while the scanner is down, unless set to let them through', function (): void {
    fakeScanner(VirusScanner::UNAVAILABLE);
    $this->actingAs($this->owner)->post('/_upload-check', ['photo' => UploadedFile::fake()->image('me.jpg')])
        ->assertSessionHasErrors(['photo' => 'We couldn’t check this file for viruses just now, so it wasn’t uploaded. Please try again in a few minutes.']);

    config(['core.virus_scan.when_unavailable' => 'allow']);
    $this->actingAs($this->owner)->post('/_upload-check', ['photo' => UploadedFile::fake()->image('me.jpg')])
        ->assertSessionDoesntHaveErrors('photo');
});

it('lets clean files through, and does nothing when scanning is off', function (): void {
    fakeScanner(VirusScanner::CLEAN);
    $this->actingAs($this->owner)->post('/_upload-check', ['photo' => UploadedFile::fake()->image('me.jpg')])
        ->assertSessionDoesntHaveErrors('photo');
    expect(app(VirusScanner::class)->enabled())->toBeTrue();
});

it('reads clamd’s answers', function (): void {
    expect(VirusScanner::read('stream: OK'))->toBe(['result' => 'clean', 'signature' => null])
        ->and(VirusScanner::read('stream: Eicar-Test-Signature FOUND'))->toBe(['result' => 'infected', 'signature' => 'Eicar-Test-Signature'])
        ->and(VirusScanner::read('INSTREAM size limit exceeded. ERROR')['result'])->toBe('unavailable');
    config(['core.virus_scan.driver' => 'off']);
    expect((new VirusScanner)->scan('/nonexistent'))->toBe(['result' => 'clean', 'signature' => null]);
});
