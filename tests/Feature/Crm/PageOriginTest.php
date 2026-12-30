<?php

declare(strict_types=1);

use Modules\Crm\Leads\PageOrigin;

/* Dec 2026: which page of the website a lead came from, in plain words, on the timeline and in the AI reply. */

it('names the page a lead came from', function (): void {
    expect(PageOrigin::label('https://acme.rightally.site/agents/jane-doe'))->toBe('Jane Doe\'s page')
        ->and(PageOrigin::label('/agents/jane-doe/homes/01ABC/12-oak-st'))->toBe('a home on Jane Doe\'s page')
        ->and(PageOrigin::label('/agents/jane-doe/home-value'))->toBe('the home value page on Jane Doe\'s page')
        ->and(PageOrigin::label('https://acme.rightally.site/agents/jane-doe/card'))->toBe('Jane Doe\'s business card')
        ->and(PageOrigin::label('/homes/01ABC/12-oak-st?x=1'))->toBe('a home for sale on the website')
        ->and(PageOrigin::label('/blog/first-time-buyers'))->toBe('the blog')
        ->and(PageOrigin::label('https://acme.rightally.site/go/home-value-bellaire'))->toBe('a funnel page') // Story 13
        ->and(PageOrigin::label('/'))->toBe('the home page')
        ->and(PageOrigin::label(null))->toBeNull()
        ->and(PageOrigin::label(''))->toBeNull();
});

it('names the hosted enquiry form, never its private link code (QA 28 Dec)', function (): void {
    expect(PageOrigin::label('https://lonestar.rightally.app/l/Lhhme8dsZiSWi7rX5hp8zHNnRA8c3ODCx6F1qixI'))->toBe('the online enquiry form')
        ->and(PageOrigin::label('/p/01MAMEMVB387KVFKVDDBQKC6J7'))->toBe('a page on the website');
});
