<?php

namespace SilverStripe\Reports\Tests\Api;

use PHPUnit\Framework\Attributes\DataProvider;
use SilverStripe\Admin\Tests\Contract\PageApiTestCase;
use SilverStripe\Control\HTTPResponse;
use SilverStripe\Core\Config\Config;
use SilverStripe\Reports\Report;
use SilverStripe\Reports\Tests\Api\ReportHandlerTest\BuildSpy;
use SilverStripe\Reports\Tests\Api\ReportHandlerTest\NoteReport;
use SilverStripe\Reports\Tests\Api\ReportHandlerTest\ReportNote;
use SilverStripe\Reports\Tests\ReportTest\FakeReport;
use SilverStripe\Security\Security;
use SilverStripe\Security\SecurityToken;
use stdClass;

class ReportHandlerTest extends PageApiTestCase
{
    protected static $extra_dataobjects = [
        ReportNote::class,
    ];

    private const BASE = 'admin/api/reports/reports';

    private const NOTE = 'SilverStripe-Reports-Tests-Api-ReportHandlerTest-NoteReport';

    private const STAGE = 'SilverStripe-Reports-Tests-Api-ReportHandlerTest-StageReport';

    private const ARRAY_ROWS = 'SilverStripe-Reports-Tests-Api-ReportHandlerTest-ArrayRowsReport';

    private const BROKEN_LINKS = 'SilverStripe-CMS-Reports-BrokenLinksReport';

    private const SECURITY = 'SilverStripe-Reports-SecurityReport-Reports-UserSecurityReport';

    private function createNote(string $title, int $score, string $colour): ReportNote
    {
        $note = ReportNote::create(['Title' => $title, 'Score' => $score, 'Colour' => $colour]);
        $note->write();
        return $note;
    }

    private function createAlphaAndBravo(): array
    {
        return [$this->createNote('Alpha', 3, 'red'), $this->createNote('Bravo', 7, 'blue')];
    }

    private function readRows(string $name, string $query = ''): HTTPResponse
    {
        return $this->send('GET', ReportHandlerTest::BASE . "/$name/rows" . $query, null, 'report-rows');
    }

    private function sendExport(string $name, array|object $body): HTTPResponse
    {
        $this->session()->set(SecurityToken::get_default_name(), 'jig-token');
        return $this->mainSession->sendRequest(
            'POST',
            ReportHandlerTest::BASE . "/$name:export",
            [],
            ['Content-Type' => 'application/json', 'Accept' => 'application/json', 'X-SecurityID' => 'jig-token'],
            null,
            json_encode($body)
        );
    }

    private function parseCsv(HTTPResponse $response): array
    {
        return array_map('str_getcsv', preg_split('/\r?\n/', trim((string) $response->getBody())));
    }

    /**
     * @return array<int, array> each item with its keys sorted
     */
    private function sortedItems(array $body): array
    {
        return array_map(function (array $item): array {
            ksort($item);
            return $item;
        }, $body['items']);
    }

    private function menuItem(string $code): array
    {
        $response = $this->send('GET', 'admin/api/admin/menu', null, 'menu');
        $this->assertStatus(200, $response);
        foreach ($this->decode($response)['items'] as $item) {
            if ($item['code'] === $code) {
                return $item;
            }
        }
        $this->fail("The menu has no item $code");
    }

    /**
     * @return string[] the name of every field, searched through the children
     */
    private function collectKeys(array $fields): array
    {
        $keys = [];
        foreach ($fields as $field) {
            foreach (array_keys($field['data'] ?? []) as $key) {
                $keys[] = $key;
            }
            foreach (array_keys($field) as $key) {
                $keys[] = $key;
            }
            if (!empty($field['children'])) {
                $keys = array_merge($keys, $this->collectKeys($field['children']));
            }
        }
        return $keys;
    }

    private function stateEntry(array $filterSchema, string $name): array
    {
        foreach ($filterSchema['state']['fields'] as $entry) {
            if ($entry['name'] === $name) {
                return $entry;
            }
        }
        $this->fail("The state has no entry $name");
    }

    public function testReportListHoldsEveryReportTheAdministratorCanView(): void
    {
        $this->actAs('administrator');
        $expected = [];
        foreach (Report::get_reports() as $report) {
            if ($report->canView(Security::getCurrentUser())) {
                $expected[] = str_replace('\\', '-', get_class($report));
            }
        }
        $response = $this->send('GET', ReportHandlerTest::BASE, null, 'plain-list');
        $this->assertStatus(200, $response);
        $body = $this->decode($response);
        $this->assertSame($expected, array_column($body['items'], 'name'));
        $noteItem = null;
        foreach ($body['items'] as $item) {
            $keys = array_keys($item);
            sort($keys);
            $this->assertSame(['description', 'name', 'title'], $keys);
            if ($item['name'] === ReportHandlerTest::NOTE) {
                $noteItem = $item;
            }
        }
        ksort($noteItem);
        $this->assertSame(
            ['description' => 'Lists the test notes', 'name' => ReportHandlerTest::NOTE, 'title' => 'Notes report'],
            $noteItem
        );
        $this->assertNotContains(
            'SilverStripe-Reports-Tests-ReportAdminTest-CannotViewReport',
            array_column($body['items'], 'name')
        );
    }

    public function testViewerListLeavesOutTheReportsTheViewerCannotView(): void
    {
        $this->actAs('viewer');
        $response = $this->send('GET', ReportHandlerTest::BASE, null, 'plain-list');
        $this->assertStatus(200, $response);
        $names = array_column($this->decode($response)['items'], 'name');
        $this->assertContains('SilverStripe-CMS-Reports-BrokenLinksReport', $names);
        $this->assertContains(ReportHandlerTest::NOTE, $names);
        $this->assertNotContains(ReportHandlerTest::SECURITY, $names);
        $this->assertNotContains('SilverStripe-Reports-Tests-ReportAdminTest-CannotViewReport', $names);
    }

    public function testUserWhoCanViewNoReportGetsForbiddenOnTheList(): void
    {
        $this->actAs('no-permissions');
        $this->assertSingleError(403, 'forbidden', $this->send('GET', ReportHandlerTest::BASE, null, 'plain-list'));
    }

    public static function provideAnonymousIsUnauthenticated(): array
    {
        $broken = ReportHandlerTest::BASE . '/' . ReportHandlerTest::BROKEN_LINKS;
        return [
            'list' => ['method' => 'GET', 'url' => ReportHandlerTest::BASE, 'body' => null],
            'detail' => ['method' => 'GET', 'url' => $broken, 'body' => null],
            'rows' => ['method' => 'GET', 'url' => "$broken/rows", 'body' => null],
            'export' => ['method' => 'POST', 'url' => "$broken:export", 'body' => new stdClass()],
        ];
    }

    #[DataProvider('provideAnonymousIsUnauthenticated')]
    public function testAnonymousIsUnauthenticated(string $method, string $url, ?object $body): void
    {
        $this->actAs('anonymous');
        $this->assertSingleError(401, 'unauthenticated', $this->send($method, $url, $body, 'plain-list'));
    }

    public function testDetailHoldsNameTitleDescriptionColumnsAndFilterSchema(): void
    {
        NoteReport::$formatted = false;
        $this->actAs('administrator');
        $response = $this->send('GET', ReportHandlerTest::BASE . '/' . ReportHandlerTest::NOTE, null, 'report-detail');
        $this->assertStatus(200, $response);
        $body = $this->decode($response);
        $this->assertSame(ReportHandlerTest::NOTE, $body['name']);
        $this->assertSame('Notes report', $body['title']);
        $this->assertSame('Lists the test notes', $body['description']);
        $this->assertSame(
            [
                ['name' => 'Title', 'title' => 'Note title'],
                ['name' => 'Score', 'title' => 'Score'],
                ['name' => 'Colour', 'title' => 'Colour'],
            ],
            $body['columns']
        );
        $keys = array_keys($body['filterSchema']);
        sort($keys);
        $this->assertSame(['schema', 'state'], $keys);
        $this->assertSame(['Colour', 'ParentPage'], array_column($body['filterSchema']['schema']['fields'], 'name'));
        $source = $this->stateEntry($body['filterSchema'], 'Colour')['source'];
        $this->assertSame(['', 'red', 'blue'], array_column($source, 'value'));
        $this->assertSame(['Any', 'Red', 'Blue'], array_column($source, 'title'));
        $this->assertFalse(NoteReport::$formatted);
    }

    public function testFilterSchemaHasNoFieldUrls(): void
    {
        $this->actAs('administrator');
        $response = $this->send('GET', ReportHandlerTest::BASE . '/' . ReportHandlerTest::NOTE, null, 'report-detail');
        $this->assertStatus(200, $response);
        $filterSchema = $this->decode($response)['filterSchema'];
        $fields = $filterSchema['schema']['fields'];
        foreach ($this->collectKeys($fields) as $key) {
            $this->assertDoesNotMatchRegularExpression('/^url/i', (string) $key);
            $this->assertDoesNotMatchRegularExpression('/(url|link|endpoint)$/i', (string) $key);
        }
        $this->assertStringNotContainsString('/field/', json_encode($filterSchema));
        $this->assertContains('ParentPage', array_column($fields, 'name'));
    }

    public function testBrokenLinksReportServesItsOwnFiltersUnderTheirOwnNames(): void
    {
        $this->actAs('editor');
        $response = $this->send(
            'GET',
            ReportHandlerTest::BASE . '/' . ReportHandlerTest::BROKEN_LINKS,
            null,
            'report-detail'
        );
        $this->assertStatus(200, $response);
        $body = $this->decode($response);
        $this->assertSame(['CheckSite', 'Reason'], array_column($body['filterSchema']['schema']['fields'], 'name'));
        $this->assertSame(
            ['Published', 'Draft'],
            array_column($this->stateEntry($body['filterSchema'], 'CheckSite')['source'], 'value')
        );
        $this->assertSame(
            ['', 'BROKENFILE', 'BROKENLINK', 'VPBROKENLINK', 'RPBROKENLINK'],
            array_column($this->stateEntry($body['filterSchema'], 'Reason')['source'], 'value')
        );
        $this->assertSame('Broken links report', $body['title']);
    }

    public function testReportWithNoParameterFieldsHasNullFilterSchema(): void
    {
        $this->actAs('administrator');
        $response = $this->send(
            'GET',
            ReportHandlerTest::BASE . '/SilverStripe-Reports-Tests-ReportTest-FakeReport',
            null,
            'report-detail'
        );
        $this->assertStatus(200, $response);
        $body = $this->decode($response);
        $this->assertArrayHasKey('filterSchema', $body);
        $this->assertNull($body['filterSchema']);
        $this->assertSame([['name' => 'Title', 'title' => 'Page Title']], $body['columns']);
        $this->assertSame('Report title', $body['title']);
    }

    public static function provideReportTheUserCannotViewIsForbidden(): array
    {
        $url = ReportHandlerTest::BASE . '/' . ReportHandlerTest::SECURITY;
        return [
            'detail' => ['method' => 'GET', 'url' => $url, 'body' => null],
            'rows' => ['method' => 'GET', 'url' => "$url/rows", 'body' => null],
            'export' => ['method' => 'POST', 'url' => "$url:export", 'body' => new stdClass()],
        ];
    }

    #[DataProvider('provideReportTheUserCannotViewIsForbidden')]
    public function testReportTheUserCannotViewIsForbidden(string $method, string $url, ?object $body): void
    {
        $this->actAs('viewer');
        $this->assertSingleError(403, 'forbidden', $this->send($method, $url, $body, 'report-detail'));
    }

    public static function provideNameThatIsNotAReportIsNotFound(): array
    {
        return [
            'base report' => ['name' => 'SilverStripe-Reports-Report', 'exclude' => false],
            'abstract report' => [
                'name' => 'SilverStripe-Reports-Tests-ReportTest-FakeReportAbstract',
                'exclude' => false,
            ],
            'excluded report' => ['name' => 'SilverStripe-Reports-Tests-ReportTest-FakeReport', 'exclude' => true],
            'unknown name' => ['name' => 'Nope-Nope', 'exclude' => false],
        ];
    }

    #[DataProvider('provideNameThatIsNotAReportIsNotFound')]
    public function testNameThatIsNotAReportIsNotFound(string $name, bool $exclude): void
    {
        if ($exclude) {
            Config::modify()->merge(Report::class, 'excluded_reports', [FakeReport::class]);
        }
        $this->actAs('administrator');
        $response = $this->send('GET', ReportHandlerTest::BASE . '/' . $name, null, 'report-detail');
        $this->assertSingleError(404, 'not_found', $response);
    }

    public function testMemberClassNameIsNotFoundOnEveryRoute(): void
    {
        $this->actAs('administrator');
        $url = ReportHandlerTest::BASE . '/SilverStripe-Security-Member';
        $this->assertSingleError(404, 'not_found', $this->send('GET', $url, null, 'report-detail'));
        $this->assertSingleError(404, 'not_found', $this->send('GET', "$url/rows", null, 'report-rows'));
        $this->assertSingleError(404, 'not_found', $this->send('POST', "$url:export", new stdClass(), 'report-rows'));
    }

    public function testHandlerNeverBuildsAnObjectOfTheClassANameGives(): void
    {
        BuildSpy::$built = false;
        $this->actAs('administrator');
        $name = 'SilverStripe-Reports-Tests-Api-ReportHandlerTest-BuildSpy';
        $this->assertSingleError(
            404,
            'not_found',
            $this->send('GET', ReportHandlerTest::BASE . "/$name", null, 'report-detail')
        );
        $this->assertSingleError(404, 'not_found', $this->readRows($name));
        $this->assertFalse(BuildSpy::$built);
    }

    public function testRowsHoldOneKeyPerColumnWithRawValuesAndAnIdForARecord(): void
    {
        NoteReport::$formatted = false;
        [$alpha, $bravo] = $this->createAlphaAndBravo();
        $this->actAs('administrator');
        $response = $this->readRows(ReportHandlerTest::NOTE);
        $this->assertStatus(200, $response);
        $body = $this->decode($response);
        $this->assertSame(2, $body['total']);
        $this->assertSame(20, $body['limit']);
        $this->assertSame(0, $body['offset']);
        $this->assertSame(
            [
                ['Colour' => 'red', 'ID' => (int) $alpha->ID, 'Score' => 3, 'Title' => 'Alpha'],
                ['Colour' => 'blue', 'ID' => (int) $bravo->ID, 'Score' => 7, 'Title' => 'Bravo'],
            ],
            $this->sortedItems($body)
        );
        $this->assertStringContainsString('private', $response->getHeader('Cache-Control'));
        $this->assertFalse(NoteReport::$formatted);
    }

    public function testRowThatIsNotARecordHasNoId(): void
    {
        $this->actAs('administrator');
        $response = $this->readRows(ReportHandlerTest::ARRAY_ROWS);
        $this->assertStatus(200, $response);
        $body = $this->decode($response);
        $this->assertSame(
            [['Count' => 1, 'Label' => 'One'], ['Count' => 2, 'Label' => 'Two']],
            $this->sortedItems($body)
        );
        $this->assertSame(2, $body['total']);
    }

    public function testRowsTakeFiltersForParameterFieldsAndIgnoreAnyOtherName(): void
    {
        $this->createAlphaAndBravo();
        $this->actAs('administrator');
        $response = $this->readRows(ReportHandlerTest::NOTE, '?filters[Colour]=red');
        $this->assertStatus(200, $response);
        $body = $this->decode($response);
        $this->assertSame(['Alpha'], array_column($body['items'], 'Title'));
        $this->assertSame(1, $body['total']);
        $response = $this->readRows(ReportHandlerTest::NOTE, '?filters[Title]=Bravo');
        $this->assertStatus(200, $response);
        $body = $this->decode($response);
        $this->assertSame(['Alpha', 'Bravo'], array_column($body['items'], 'Title'));
        $this->assertSame(2, $body['total']);
    }

    public static function provideRowsPageWithLimitAndOffsetAndRefuseABadLimit(): array
    {
        return [
            'second page' => ['query' => '?limit=1&offset=1', 'status' => 200, 'titles' => ['Bravo']],
            'zero limit' => ['query' => '?limit=0', 'status' => 400, 'titles' => []],
            'limit over 100' => ['query' => '?limit=101', 'status' => 400, 'titles' => []],
        ];
    }

    #[DataProvider('provideRowsPageWithLimitAndOffsetAndRefuseABadLimit')]
    public function testRowsPageWithLimitAndOffsetAndRefuseABadLimit(string $query, int $status, array $titles): void
    {
        $this->createAlphaAndBravo();
        $this->actAs('administrator');
        $response = $this->readRows(ReportHandlerTest::NOTE, $query);
        if ($status === 400) {
            $this->assertSingleError(400, 'invalid_paging', $response);
            return;
        }
        $this->assertStatus(200, $response);
        $body = $this->decode($response);
        $this->assertSame($titles, array_column($body['items'], 'Title'));
        $this->assertSame(2, $body['total']);
        $this->assertSame(1, $body['limit']);
        $this->assertSame(1, $body['offset']);
    }

    public function testRowsReadInTheDraftReadingModeAndAReportThatNamesLiveStillReadsLive(): void
    {
        $this->createPublishedPage('Staged live');
        $this->createPage('Staged draft');
        $this->actAs('administrator');
        $response = $this->readRows(ReportHandlerTest::STAGE);
        $this->assertStatus(200, $response);
        $this->assertSame(['Staged draft', 'Staged live'], array_column($this->decode($response)['items'], 'Title'));
        $response = $this->readRows(ReportHandlerTest::STAGE, '?filters[Stage]=Live');
        $this->assertStatus(200, $response);
        $this->assertSame(['Staged live'], array_column($this->decode($response)['items'], 'Title'));
    }

    public function testRowsCostTheSameNumberOfQueriesForTwoRowsAndForTen(): void
    {
        $this->createAlphaAndBravo();
        $this->actAs('administrator');
        $this->readRows(ReportHandlerTest::NOTE);
        $response = $this->readRows(ReportHandlerTest::NOTE);
        $this->assertStatus(200, $response);
        $small = $this->decode($response);
        $smallCount = $this->queryCountOf($response);
        for ($i = 1; $i <= 8; $i++) {
            $this->createNote("Extra $i", $i, 'red');
        }
        $this->actAs('administrator');
        $this->readRows(ReportHandlerTest::NOTE);
        $response = $this->readRows(ReportHandlerTest::NOTE);
        $this->assertStatus(200, $response);
        $large = $this->decode($response);
        $largeCount = $this->queryCountOf($response);
        $this->assertCount(2, $small['items']);
        $this->assertCount(10, $large['items']);
        $this->assertGreaterThan(0, $smallCount);
        $this->assertSame($smallCount, $largeCount);
    }

    public function testExportAnswersTheCsvFileWithTitlesAndRawValues(): void
    {
        NoteReport::$formatted = false;
        $this->createAlphaAndBravo();
        $this->actAs('administrator');
        $response = $this->sendExport(ReportHandlerTest::NOTE, new stdClass());
        $this->assertStatus(200, $response);
        $this->assertStringStartsWith('text/csv', $response->getHeader('Content-Type'));
        $this->assertMatchesRegularExpression(
            '/^attachment;.*filename="?[^"]+\.csv"?$/',
            $response->getHeader('Content-Disposition')
        );
        $this->assertSame(
            [['Note title', 'Score', 'Colour'], ['Alpha', '3', 'red'], ['Bravo', '7', 'blue']],
            $this->parseCsv($response)
        );
        $this->assertFalse(NoteReport::$formatted);
    }

    public function testExportHoldsEveryRowWithNoPagingAndHonoursFilters(): void
    {
        for ($i = 1; $i <= 21; $i++) {
            $this->createNote(sprintf('Note %02d', $i), $i, 'red');
        }
        $this->createNote('Zulu', 0, 'blue');
        $this->actAs('administrator');
        $response = $this->sendExport(ReportHandlerTest::NOTE, new stdClass());
        $this->assertStatus(200, $response);
        $this->assertCount(23, $this->parseCsv($response));
        $response = $this->sendExport(ReportHandlerTest::NOTE, ['filters' => ['Colour' => 'blue']]);
        $this->assertStatus(200, $response);
        $this->assertSame(
            [['Note title', 'Score', 'Colour'], ['Zulu', '0', 'blue']],
            $this->parseCsv($response)
        );
    }

    public function testExportWhoseFiltersIsNotAnObjectIsUnprocessableInTheJsonErrorEnvelope(): void
    {
        $this->actAs('administrator');
        $response = $this->send(
            'POST',
            ReportHandlerTest::BASE . '/' . ReportHandlerTest::NOTE . ':export',
            ['filters' => 'blue'],
            'report-rows'
        );
        $this->assertSingleError(422, 'validation_failed', $response, 'filters');
        $this->assertStringStartsWith('application/json', $response->getHeader('Content-Type'));
    }

    public function testExportWithoutTheCsrfHeaderIsRefused(): void
    {
        $this->actAs('administrator');
        $response = $this->apiPost(
            ReportHandlerTest::BASE . '/' . ReportHandlerTest::BROKEN_LINKS . ':export',
            'report-rows',
            new stdClass()
        );
        $this->assertStatus(403, $response);
        $this->assertSame('invalid_csrf_token', $this->decode($response)['errors'][0]['code']);
    }

    public function testReportsMenuSectionIsAPlaceholderWhoseResourcesHoldTheReportsResource(): void
    {
        $this->actAs('editor');
        $item = $this->menuItem('SilverStripe-Reports-ReportAdmin');
        $this->assertSame('placeholder', $item['type']);
        $this->assertArrayHasKey('resources', $item);
        $this->assertCount(1, $item['resources']);
        $this->assertSame('reports', $item['resources'][0]['name']);
        $this->assertIsString($item['resources'][0]['title']);
        $this->assertNotSame('', $item['resources'][0]['title']);
        $this->assertArrayNotHasKey('componentFile', $item);
    }
}
