<?php
declare(strict_types=1);

$testAccount = ['name' => 'Household'];

function current_account(): ?array
{
    global $testAccount;
    return $testAccount;
}

function config(): array
{
    return ['base_url' => '/grocery-test'];
}

require __DIR__ . '/../src/helpers.php';
require __DIR__ . '/../src/layout.php';

function header_xpath(): DOMXPath
{
    ob_start();
    page_header('Shop', 'shop');
    page_footer();
    $html = ob_get_clean();
    $document = new DOMDocument();
    $document->loadHTML($html, LIBXML_NOERROR | LIBXML_NOWARNING);
    return new DOMXPath($document);
}

function check_navigation(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$xpath = header_xpath();
$desktop = $xpath->query('//header/nav/a | //header/div[contains(@class, "account")]/a');
$mobile = $xpath->query('//details[contains(@class, "mobile-menu")]/nav/a');
$hrefs = static fn(DOMNodeList $links): array => array_map(
    static fn(DOMElement $link): string => $link->getAttribute('href'),
    iterator_to_array($links)
);
check_navigation($hrefs($desktop) === $hrefs($mobile), 'Mobile links do not match desktop navigation.');
check_navigation($xpath->query('//details[contains(@class, "mobile-menu")]')->length === 1,
    'Signed-in users need a mobile menu.');
check_navigation($xpath->query('//details[contains(@class, "mobile-menu")]/nav/a[@aria-current="page" and @href="/grocery-test/?p=shop"]')->length === 1,
    'The current mobile page must be identified.');
check_navigation($xpath->query('//details[contains(@class, "mobile-menu")]/nav/a[@href="/grocery-test/?p=logout"]')->length === 1,
    'The mobile menu must include logout.');
check_navigation($xpath->query('//header/div[contains(@class, "account")]/a[@href="/grocery-test/?p=account"]')->length === 1
    && $xpath->query('//details[contains(@class, "mobile-menu")]/nav/a[@href="/grocery-test/?p=account"]')->length === 1,
    'Desktop and mobile navigation must include the account page.');
check_navigation(trim($xpath->query('//header/div[contains(@class, "account")]//*[@class="account-name"]')->item(0)->textContent) === $testAccount['name'],
    'The account-name element must contain only the signed-in name for development browser sign-in.');

$testAccount = null;
$xpath = header_xpath();
check_navigation($xpath->query('//details[contains(@class, "mobile-menu")]')->length === 0,
    'Signed-out users must not see the account navigation.');

echo "Mobile navigation tests passed.\n";
