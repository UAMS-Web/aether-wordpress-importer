<?php

declare(strict_types=1);

/**
 * Tests `AttachmentDetails`, which finds the WordPress title and page of a file by its address.
 *
 * @command  php vendor/bin/pest tests/Integration/AttachmentDetailsTest.php
 */

use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Assets\AttachmentDetails;
use UAMSWeb\Aether\WordPressImporter\Tests\StatamicTestCase;

uses(StatamicTestCase::class);

/**
 * A WordPress attachment.
 *
 * @param  string  $url  The address of its file
 * @param  string  $title  Its title
 * @param  string  $page  The address of its page
 */
function attachmentDetailsItem(string $url, string $title, string $page = ''): SimpleXMLElement
{
    $item = \simplexml_load_string('<item xmlns:wp="http://wordpress.org/export/1.2/">'
        ."<title>{$title}</title><link>{$page}</link><wp:attachment_url>{$url}</wp:attachment_url></item>");
    \assert($item instanceof SimpleXMLElement);

    return $item;
}

it('finds a file by each form of its address', function (string $url): void {
    $details = new AttachmentDetails([
        'not an attachment',
        attachmentDetailsItem('https://example.org/2020/Plan%20A.jpg', 'Plan &amp;amp; map', ' https://example.org/plan/ '),
    ]);

    expect($details->title($url))->toBe('Plan & map')
        ->and($details->pageUrl($url))->toBe('https://example.org/plan/');
})->with([
    'as WordPress has it' => ['https://example.org/2020/Plan%20A.jpg'],
    'without encoding' => ['https://example.org/2020/Plan A.jpg'],
    'another scheme' => ['http://example.org/2020/Plan%20A.jpg'],
    'another case of the host' => ['https://Example.ORG/2020/Plan%20A.jpg'],
    'a query and a fragment' => ['https://example.org/2020/Plan%20A.jpg?x=1#page=2'],
    'a smaller size' => ['https://example.org/2020/Plan%20A-300x200.jpg'],
    'spaces around it' => [' https://example.org/2020/Plan%20A.jpg '],
]);

it('finds nothing for an address the export does not hold', function (string $url): void {
    $details = new AttachmentDetails([
        attachmentDetailsItem('', 'No file', 'https://example.org/none/'),
        attachmentDetailsItem('https://example.org/2020/a.pdf', 'A', 'https://example.org/a/'),
    ]);

    expect($details->title($url))->toBeNull()
        ->and($details->pageUrl($url))->toBeNull();
})->with([
    'another file' => ['https://example.org/2020/b.pdf'],
    'another host' => ['https://example.net/2020/a.pdf'],
    'another case of the path' => ['https://example.org/2020/A.pdf'],
    'a letter moved from the host to the path' => ['https://xample.org/2020/a.pdfe'],
    'no host' => ['/2020/a.pdf'],
    'no address' => [''],
]);

it('has nothing for a file without a title or page', function (): void {
    $details = new AttachmentDetails([attachmentDetailsItem('https://example.org/a.pdf', '')]);

    expect($details->title('https://example.org/a.pdf'))->toBeNull()
        ->and($details->pageUrl('https://example.org/a.pdf'))->toBeNull();
});

it('prefers a file whose own name ends like a size, and the first of two with one address', function (): void {
    $details = new AttachmentDetails([
        attachmentDetailsItem('https://example.org/plan.jpg', 'Whole'),
        attachmentDetailsItem('https://example.org/plan-800x600.jpg', 'Sized'),
        attachmentDetailsItem('https://example.org/plan.jpg', 'Repeated'),
    ]);

    expect($details->title('https://example.org/plan-800x600.jpg'))->toBe('Sized')
        ->and($details->title('https://example.org/plan-300x200.jpg'))->toBe('Whole');
});
