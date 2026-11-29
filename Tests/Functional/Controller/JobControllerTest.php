<?php

/*
 * Copyright (c) 2025-2026 Netresearch DTT GmbH
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace Netresearch\NrRepurpose\Tests\Functional\Controller;

use DateTimeImmutable;
use DateTimeZone;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Masterminds\HTML5;
use Netresearch\NrRepurpose\Controller\JobController;
use Netresearch\NrRepurpose\Domain\ValueObject\SourceReport;
use Netresearch\NrRepurpose\Persistence\JobProcessingRepository;
use Netresearch\NrRepurpose\Tests\Functional\AbstractFunctionalTestCase;
use Netresearch\NrRepurpose\Tests\Functional\Controller\Fixtures\QueryCountingMiddleware;
use Netresearch\NrRepurpose\Tests\Functional\Controller\Fixtures\RecordingLogWriter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\LogLevel;
use TYPO3\CMS\Backend\Routing\Router;
use TYPO3\CMS\Core\Configuration\ExtensionConfiguration;
use TYPO3\CMS\Core\Configuration\SiteWriter;
use TYPO3\CMS\Core\Core\SystemEnvironmentBuilder;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Http\NormalizedParams;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Core\Localization\LanguageServiceFactory;
use TYPO3\CMS\Core\Messaging\FlashMessage;
use TYPO3\CMS\Core\Messaging\FlashMessageService;
use TYPO3\CMS\Core\Security\ContentSecurityPolicy\ConsumableNonce;
use TYPO3\CMS\Core\Type\ContextualFeedbackSeverity;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Extbase\Configuration\ConfigurationManagerInterface;
use TYPO3\CMS\Extbase\Mvc\Controller\MvcPropertyMappingConfigurationService;
use TYPO3\CMS\Extbase\Mvc\ExtbaseRequestParameters;
use TYPO3\CMS\Extbase\Mvc\Request as ExtbaseRequest;
use TYPO3\CMS\Extbase\Persistence\PersistenceManagerInterface;
use TYPO3\CMS\Extbase\Service\ExtensionService;

/**
 * Renders the module actions through the real module stack: the new-job form's
 * script reaches the browser in a form the backend Content Security Policy
 * lets run (an ES module from the import map, not an inline <script> without
 * a nonce, which the browser refuses, leaving the double-submit guard dead),
 * the module stylesheet is linked, and the job list keeps a long source URL
 * on one line.
 */
#[CoversClass(JobController::class)]
final class JobControllerTest extends AbstractFunctionalTestCase
{
    /** Page tree with the source pages a job can start from. */
    private const string SOURCE_PAGES_FIXTURE = '/../Source/Fixtures/SourcePages.csv';

    /** Label of fixture page 10 as the source picker shows it. */
    private const string SOURCE_PAGE_LABEL = 'About [10]';

    /** Source URL of the jobs these tests create. */
    private const string REPORT_URL = 'https://example.com/report';

    private const string MODULE_SPECIFIER = '@netresearch/nr-repurpose/job-new.js';

    private const string RETRY_BUTTON = 'Start this job again';

    private const int ADMIN = 1;

    private const int JOBS_PER_PAGE = 25;

    /** A non-admin without the approve permission. */
    private const int EDITOR = 2;

    /** A non-admin whose group grants nrrepurpose:approve_artifacts. */
    private const int REVIEWER = 3;

    /** @var array<string, mixed> */
    protected array $configurationToUseInTestInstance = [
        'DB' => [
            'Connections' => [
                'Default' => [
                    'driverMiddlewares' => [
                        'nrrepurpose-query-counter' => ['target' => QueryCountingMiddleware::class],
                    ],
                ],
            ],
        ],
        'LOG' => [
            'Netresearch' => [
                'NrRepurpose' => [
                    'Controller' => [
                        'writerConfiguration' => [
                            LogLevel::WARNING => [RecordingLogWriter::class => []],
                        ],
                    ],
                ],
            ],
        ],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->importCSVDataSet(__DIR__ . '/Fixtures/BeUsers.csv');
        RecordingLogWriter::$records      = [];
        QueryCountingMiddleware::$queries = [];
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['BE_USER'], $GLOBALS['TYPO3_REQUEST'], $GLOBALS['LANG']);
        RecordingLogWriter::$records      = [];
        QueryCountingMiddleware::$queries = [];
        parent::tearDown();
    }

    #[Test]
    public function newActionRendersNoInlineScriptWithoutNonce(): void
    {
        $body = $this->renderNewAction();

        self::assertStringNotContainsString("form.addEventListener('submit'", $body);

        self::assertGreaterThan(0, preg_match_all('/<script\b[^>]*>/i', $body, $matches));
        foreach ($matches[0] as $tag) {
            self::assertMatchesRegularExpression(
                '/\s(?:src|nonce)=/i',
                $tag,
                'Every script element must carry a src or a nonce, or the backend CSP blocks it: ' . $tag,
            );
        }
    }

    #[Test]
    public function newActionLoadsTheSubmitFeedbackModule(): void
    {
        $body = $this->renderNewAction();

        // The import map alone proves nothing here: ModuleTemplate includes every
        // registered import, loaded or not. A module the page actually loads is
        // rendered by JavaScriptRenderer as <script type="module" src="…">, with the
        // URL resolved through Configuration/JavaScriptModules.php (an unresolvable
        // specifier throws instead of rendering). So this tag exists only if
        // newAction() loaded the module AND the prefix is registered.
        self::assertMatchesRegularExpression(
            '#<script type="module" async="async" src="[^"]*nr_repurpose/Resources/Public/JavaScript/job-new\.js(?:\?[^"]*)?"#',
            $body,
            'The new-job page must load ' . self::MODULE_SPECIFIER . ' as an ES module.',
        );
        self::assertFileExists(GeneralUtility::getFileAbsFileName('EXT:nr_repurpose/Resources/Public/JavaScript/job-new.js'));
    }

    #[Test]
    public function newActionStartsOnThePageOfTheModule(): void
    {
        $this->importCSVDataSet(__DIR__ . self::SOURCE_PAGES_FIXTURE);

        $document = $this->parse($this->renderAction('new', [], ['id' => '10']));

        self::assertSame('10', $this->element($document, 'nrrepurpose-sourcePage')->getAttribute('value'));
        self::assertSame(self::SOURCE_PAGE_LABEL, trim($this->element($document, 'nrrepurpose-sourcePage-item')->textContent));
        $selected = $this->xpath($document, '//select[@id="nrrepurpose-sourceType"]/option[@selected]');
        self::assertCount(1, $selected);
        self::assertSame('page', $selected[0]->getAttribute('value'));
        self::assertStringContainsString('expandPage=10', $this->element($document, 'nrrepurpose-sourcePage-browse')->getAttribute('data-browser-url'));
    }

    #[Test]
    public function newActionIgnoresAPageTheUserMayNotRead(): void
    {
        $this->importCSVDataSet(__DIR__ . self::SOURCE_PAGES_FIXTURE);

        $document = $this->parse((string) $this->dispatch('new', [], self::EDITOR, 'GET', ['id' => '2'])->getBody());

        self::assertSame('', $this->element($document, 'nrrepurpose-sourcePage')->getAttribute('value'));
        self::assertSame('', trim($this->element($document, 'nrrepurpose-sourcePage-item')->textContent));
        $selected = $this->xpath($document, '//select[@id="nrrepurpose-sourceType"]/option[@selected]');
        self::assertSame('url', $selected === [] ? 'url' : $selected[0]->getAttribute('value'));
    }

    /** The core's element browser, each set up for what it may pick and for reporting by event. */
    #[Test]
    public function newActionPointsThePickersAtTheElementBrowser(): void
    {
        $document = $this->parse($this->renderNewAction());

        $expected = [
            'nrrepurpose-sourcePage-browse' => ['mode' => 'db', 'allowedTypes' => 'pages', 'fieldReference' => 'nrrepurpose-sourcePage'],
            'nrrepurpose-sourceFile-browse' => ['mode' => 'file', 'allowedTypes' => 'pdf', 'fieldReference' => 'nrrepurpose-sourceFile'],
        ];
        foreach ($expected as $id => $parameters) {
            $url = $this->element($document, $id)->getAttribute('data-browser-url');
            self::assertStringContainsString('/wizard/record/browse', (string) parse_url($url, PHP_URL_PATH));
            parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
            self::assertSame($parameters + ['useEvents' => '1'], array_intersect_key($query, $parameters + ['useEvents' => '']));
        }
    }

    /** Every field a source type shows has a label pointing at it. */
    #[Test]
    public function newActionLabelsThePickersAndTheDepth(): void
    {
        $document = $this->parse($this->renderNewAction());

        foreach (['nrrepurpose-sourcePage-browse', 'nrrepurpose-sourceFile-browse', 'nrrepurpose-sourceDepth'] as $id) {
            self::assertCount(1, $this->xpath($document, sprintf('//label[@for="%s"]', $id)), $id);
            $this->element($document, $id);
        }
    }

    /** @return array<string, array{string, string}> */
    public static function sourceBlocks(): array
    {
        return [
            'source URL'  => ['nrrepurpose-sourceValue', 'url pdf_url'],
            'page picker' => ['nrrepurpose-sourcePage-browse', 'page'],
            'depth'       => ['nrrepurpose-sourceDepth', 'page'],
            'file picker' => ['nrrepurpose-sourceFile-browse', 'pdf_fal'],
            'PDF mode'    => ['nrrepurpose-pdfMode', 'pdf_url pdf_fal'],
        ];
    }

    #[Test]
    #[DataProvider('sourceBlocks')]
    public function newActionTiesEachSourceFieldToItsSourceTypes(string $id, string $types): void
    {
        $document = $this->parse($this->renderNewAction());

        $blocks = $this->xpath($document, sprintf('//*[@id="%s"]/ancestor::*[@data-source-types][1]', $id));
        self::assertCount(1, $blocks);
        self::assertSame($types, $blocks[0]->getAttribute('data-source-types'));
    }

    #[Test]
    public function createActionRefusesAPageTheUserMayNotReadAndCreatesNoJob(): void
    {
        $this->importCSVDataSet(__DIR__ . self::SOURCE_PAGES_FIXTURE);

        $response = $this->dispatch('create', $this->newJobArguments('page') + ['sourcePage' => 2], self::EDITOR, 'POST');

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(0, $this->jobCount());
        self::assertStringContainsString('may not use this page', (string) $response->getBody());
    }

    /** Only the source has to change; theme, formats and depth stay as the editor set them. */
    #[Test]
    public function aRefusedSourceKeepsWhatTheEditorFilledIn(): void
    {
        $this->importCSVDataSet(__DIR__ . self::SOURCE_PAGES_FIXTURE);
        $arguments = $this->newJobArguments('page', ['theme' => 'neutral', 'wantFaq' => '1']) + ['sourcePage' => 14, 'sourceDepth' => 0];
        $arguments['newJob'] += ['wantPodcast' => '0'];

        $response = $this->dispatch('create', $arguments, self::ADMIN, 'POST');

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(0, $this->jobCount());
        $document = $this->parse((string) $response->getBody());
        self::assertSame('neutral', $this->selectedValue($document, 'nrrepurpose-theme'));
        self::assertSame('page', $this->selectedValue($document, 'nrrepurpose-sourceType'));
        self::assertSame('14', $this->element($document, 'nrrepurpose-sourcePage')->getAttribute('value'));
        self::assertTrue($this->element($document, 'nrrepurpose-wantFaq')->hasAttribute('checked'));
        self::assertFalse($this->element($document, 'nrrepurpose-wantPodcast')->hasAttribute('checked'));
    }

    #[Test]
    public function aNewFormHasTheFormatsOfANewJobTicked(): void
    {
        $document = $this->parse($this->renderNewAction());

        self::assertTrue($this->element($document, 'nrrepurpose-wantPodcast')->hasAttribute('checked'));
        self::assertFalse($this->element($document, 'nrrepurpose-wantFaq')->hasAttribute('checked'));
    }

    #[Test]
    public function createActionStoresThePickedPageAndItsDepth(): void
    {
        $this->importCSVDataSet(__DIR__ . self::SOURCE_PAGES_FIXTURE);
        $this->createSite();

        $response = $this->dispatch('create', $this->newJobArguments('page') + ['sourcePage' => 10, 'sourceDepth' => 2], self::ADMIN, 'POST');

        self::assertSame(303, $response->getStatusCode());
        $row = GeneralUtility::makeInstance(ConnectionPool::class)->getConnectionForTable('tx_nrrepurpose_domain_model_job')
            ->select(['source_type', 'source_value', 'source_depth', 'source_label', 'source_url', 'be_user'], 'tx_nrrepurpose_domain_model_job')
            ->fetchAssociative();
        self::assertIsArray($row);
        self::assertSame(['page', '10', 2, self::SOURCE_PAGE_LABEL, 'https://www.example.org/about', self::ADMIN], [$row['source_type'], $row['source_value'], (int) $row['source_depth'], $row['source_label'], $row['source_url'], (int) $row['be_user']]);
    }

    #[Test]
    public function createActionWarnsWhenTheTreeIsOverThePageLimit(): void
    {
        $this->importCSVDataSet(__DIR__ . self::SOURCE_PAGES_FIXTURE);
        $this->get(ExtensionConfiguration::class)->set('nr_repurpose', ['maxSourcePages' => 1]);
        $this->createSite();

        $this->dispatch('create', $this->newJobArguments('page') + ['sourcePage' => 10, 'sourceDepth' => 2], 1, 'POST');

        $severities = array_column($this->flashMessages(), 1);
        self::assertContains(ContextualFeedbackSeverity::WARNING, $severities);
    }

    /** The record list heads its first column with it; without one it shows "[source_label]". */
    #[Test]
    public function theColumnOfTheRecordTitleHasALabel(): void
    {
        $tca = $GLOBALS['TCA']['tx_nrrepurpose_domain_model_job'];

        self::assertStringStartsWith('LLL:EXT:nr_repurpose/', $tca['columns'][$tca['ctrl']['label']]['label'] ?? '');
    }

    #[Test]
    public function theJobListAndResultViewShowThePickedItemsTitleAndId(): void
    {
        $job = $this->insertSourceJob(['source_type' => 'page', 'source_value' => '10', 'source_label' => self::SOURCE_PAGE_LABEL, 'source_depth' => 2]);

        self::assertStringContainsString('title="About [10]"', $this->renderAction('list'));
        $show = $this->renderAction('show', ['job' => $job]);
        self::assertStringContainsString(self::SOURCE_PAGE_LABEL, $show);
        self::assertStringContainsString('2 levels of subpages', $show);
    }

    #[Test]
    public function theResultViewShowsWhatAPageSourceLeftOut(): void
    {
        $report = new SourceReport(pagesUsed: 3, pagesFailed: 1, skippedHidden: 2, pagesLeftOut: 4, cutByPageLimit: true, cutByTextLimit: true, maxPages: 25, maxChars: 1000);
        $job    = $this->insertSourceJob(['source_type' => 'page', 'source_value' => '10', 'source_label' => self::SOURCE_PAGE_LABEL, 'source_report' => $report->toJson()]);

        $document = $this->parse($this->renderAction('show', ['job' => $job]));
        $callout  = $this->element($document, 'nrrepurpose-source-report')->textContent;

        foreach (['limit of 25 pages', 'limit of 1000 characters', '4 selected pages', '2 hidden', '1 could not be read'] as $text) {
            self::assertStringContainsString($text, $callout);
        }
    }

    /**
     * The error box of a card is not rendered for a story: a tooltip alone reaches
     * neither a keyboard nor a screen reader nor a touch screen.
     */
    #[Test]
    public function aFailedStorySlideShowsItsReasonInTheText(): void
    {
        $job        = $this->insertSourceJob(['source_type' => 'page', 'source_value' => '10']);
        $connection = GeneralUtility::makeInstance(ConnectionPool::class)->getConnectionForTable('tx_nrrepurpose_domain_model_artifact');
        $connection->insert('tx_nrrepurpose_domain_model_artifact', [
            'pid'            => 0,
            'job'            => $job,
            'type'           => 'story',
            'variant'        => 'slide-1',
            'status'         => 'failed',
            'failure_reason' => 'guardrail',
            'error_message'  => 'The text contains "Rabatt".',
        ]);

        $strip = $this->parse($this->renderAction('show', ['job' => $job]))->saveHTML();

        self::assertIsString($strip);
        self::assertMatchesRegularExpression('#<span class="d-block text-break">[^<]*Rabatt[^<]*</span>#', $strip);
    }

    /**
     * The state of the job that started this: an older failure with only the fixed text and the
     * raw step, 17 pages read. Nothing of the raw row reaches the editor, and the page says what
     * happened, what is left, what to do and whom to ask.
     */
    #[Test]
    public function aFailureFromAnOlderVersionStillExplainsItself(): void
    {
        $job = $this->insertSourceJob([
            'source_type'   => 'page',
            'source_value'  => '101',
            'status'        => 'failed',
            'progress'      => 20,
            'current_step'  => 'analyzing',
            'error_message' => 'Analysis failed',
            'tstamp'        => 1793569110,
            'source_report' => (new SourceReport(pagesUsed: 17))->toJson(),
        ]);

        $body = $this->renderAction('show', ['job' => $job]);
        $text = $this->element($this->parse($body), 'nrrepurpose-failure')->textContent;

        self::assertStringContainsString('Stopped while analysing the content', $text);
        self::assertStringContainsString('did not save the reason', $text);
        self::assertStringContainsString('17 pages were read.', $text);
        self::assertStringContainsString(self::RETRY_BUTTON, $text);
        self::assertStringContainsString('TYPO3 log (var/log)', $text);
        self::assertMatchesRegularExpression('/Job ' . $job . ', \d{4}-\d\d-\d\d \d\d:\d\d, unknown/', $text);
        self::assertStringNotContainsString('Analysis failed', $body);
        self::assertStringNotContainsString('(20%)', $body);
        self::assertStringNotContainsString('— analyzing', $body);
    }

    /** @return array<string, array{0: array<string, int|string>, 1: string}> */
    public static function failedJobs(): array
    {
        $words = 'Provider answered 401 for https://api.example.test with key sk-secret; /var/www/html/x.pdf';

        return [
            'a stored reason'       => [['failure_reason' => 'answer_unusable', 'error_message' => $words], 'neither answer could be used'],
            'a stored crash'        => [['failure_reason' => 'internal', 'error_message' => $words], 'Your source and your settings are not the cause'],
            'an older provider row' => [['failure_reason' => '', 'error_message' => $words], 'did not save the reason'],
        ];
    }

    /**
     * @param array<string, int|string> $fields
     */
    #[Test]
    #[DataProvider('failedJobs')]
    public function noProviderWordsReachTheEditorOfAFailedJob(array $fields, string $expected): void
    {
        $job = $this->insertSourceJob($fields + ['source_type' => 'page', 'source_value' => '10', 'status' => 'failed']);

        foreach (['show' => ['job' => $job], 'list' => []] as $action => $arguments) {
            $body = $this->renderAction($action, $arguments);
            self::assertStringNotContainsString('sk-secret', $body, $action);
            self::assertStringNotContainsString('/var/www/html', $body, $action);
        }

        self::assertStringContainsString($expected, $this->renderAction('show', ['job' => $job]));
    }

    #[Test]
    public function theReasonAStoredMessageWasWrittenForStaysReadable(): void
    {
        $job = $this->insertSourceJob(['source_type' => 'url', 'source_value' => 'https://example.com/', 'status' => 'failed', 'failure_reason' => 'source_unreadable', 'error_message' => 'URL returned HTTP 404: https://example.com/']);

        self::assertStringContainsString('URL returned HTTP 404', $this->renderAction('show', ['job' => $job]));
    }

    #[Test]
    public function theJobListNamesTheReasonAndHidesThePercentage(): void
    {
        $this->insertSourceJob(['source_type' => 'page', 'source_value' => '10', 'status' => 'failed', 'progress' => 20, 'failure_reason' => 'answer_unusable']);

        $body = $this->renderAction('list');

        self::assertStringContainsString('The AI answer could not be used', $body);
        self::assertStringNotContainsString('20%', $body);
    }

    #[Test]
    public function aFailedFormatExplainsItselfAndAnOlderOneKeepsItsText(): void
    {
        $job = $this->insertSourceJob(['source_type' => 'page', 'source_value' => '10', 'status' => 'partially_done', 'failure_reason' => 'some_formats_failed']);
        $this->insertArtifact($job, ['type' => 'faq', 'variant' => 'default']);
        $this->insertArtifact($job, ['type' => 'podcast', 'variant' => 'default', 'status' => 'failed', 'failure_reason' => 'not_permitted', 'error_message' => 'Not permitted']);
        $this->insertArtifact($job, ['type' => 'newsletter', 'variant' => 'default', 'status' => 'failed', 'error_message' => 'Newsletter generation failed']);

        $body = $this->renderAction('show', ['job' => $job]);

        self::assertStringContainsString('Only some of the results are finished', $body);
        self::assertStringContainsString('Finished results: 1', $body);
        self::assertStringContainsString('Your user group may not create this format', $body);
        self::assertStringNotContainsString('Newsletter generation failed', $body, 'An older row holds no text to trust');
        self::assertStringContainsString('Failed, the reason was not saved', $body);
        self::assertStringNotContainsString(self::RETRY_BUTTON, $body, 'A new run would remove the finished format');
    }

    #[Test]
    public function aPartialJobFromAnOlderVersionIsNoFailure(): void
    {
        $job = $this->insertSourceJob(['source_type' => 'page', 'source_value' => '10', 'status' => 'partially_done']);

        $body = $this->renderAction('show', ['job' => $job]);

        self::assertStringContainsString('Only some of the results are finished', $body);
        self::assertStringContainsString('some_formats_failed', $body, 'Not the texts of an unknown failure');
    }

    /** A job-wide text promises a button and says "no results", which a format card must not. */
    #[Test]
    public function aFormatCardDoesNotSpeakForTheWholeJob(): void
    {
        $job = $this->insertSourceJob(['source_type' => 'page', 'source_value' => '10', 'status' => 'partially_done', 'failure_reason' => 'some_formats_failed']);
        $this->insertArtifact($job, ['type' => 'faq', 'variant' => 'default']);
        $this->insertArtifact($job, ['type' => 'podcast', 'variant' => 'default', 'status' => 'failed', 'failure_reason' => 'answer_unusable']);

        $body = $this->renderAction('show', ['job' => $job]);

        self::assertStringContainsString('To make this format, create a new job with only this format.', $body);
        self::assertStringNotContainsString('the button below', $body);
        self::assertStringNotContainsString('No results were created', $body);
    }

    #[Test]
    public function aFailedJobWithAFinishedResultOffersNoNewRunAndSaysWhy(): void
    {
        $job = $this->insertSourceJob(['source_type' => 'page', 'source_value' => '10', 'status' => 'failed', 'failure_reason' => 'internal']);
        $this->insertArtifact($job, ['type' => 'faq', 'variant' => 'default']);

        $body = $this->renderAction('show', ['job' => $job]);

        self::assertStringNotContainsString(self::RETRY_BUTTON, $body);
        self::assertStringContainsString('To keep them, create a new job', $body);

        $this->dispatch('retry', ['job' => $job], self::ADMIN, 'POST');

        self::assertSame('failed', $this->get(JobProcessingRepository::class)->findRow($job)['status'] ?? null);
    }

    #[Test]
    public function aJobThatStandsStillSaysSo(): void
    {
        $job = $this->insertSourceJob(['source_type' => 'page', 'source_value' => '10', 'status' => 'analyzing', 'current_step' => 'analyzing', 'tstamp' => time() - 7300]);
        $now = $this->insertSourceJob(['source_type' => 'page', 'source_value' => '10', 'status' => 'analyzing', 'current_step' => 'analyzing', 'tstamp' => time()]);

        self::assertStringContainsString('This job is not moving', $this->renderAction('show', ['job' => $job]));
        $running = $this->renderAction('show', ['job' => $now]);
        self::assertStringNotContainsString('This job is not moving', $running);
        self::assertStringNotContainsString('— analyzing', $running, 'The status already says it');
    }

    #[Test]
    public function aUserWhoMayNotSeeTheJobCannotRunItAgain(): void
    {
        $job = $this->insertSourceJob(['source_type' => 'page', 'source_value' => '10', 'status' => 'failed', 'failure_reason' => 'answer_unusable', 'be_user' => self::ADMIN]);

        $this->dispatch('retry', ['job' => $job], self::EDITOR, 'POST');

        self::assertSame('failed', $this->get(JobProcessingRepository::class)->findRow($job)['status'] ?? null);
    }

    #[Test]
    public function theResultViewStaysQuietWhenEveryPageWasRead(): void
    {
        $job = $this->insertSourceJob(['source_type' => 'page', 'source_value' => '10', 'source_report' => (new SourceReport(pagesUsed: 3))->toJson()]);

        self::assertStringNotContainsString('nrrepurpose-source-report', $this->renderAction('show', ['job' => $job]));
    }

    #[Test]
    public function newActionRendersAnEmptyStatusRegionForTheSubmitState(): void
    {
        $body = $this->renderNewAction();

        // job-new.js writes the submitting label into this region; a live region is
        // announced only when it is already in the page before its text changes.
        self::assertMatchesRegularExpression(
            '#<span class="visually-hidden" role="status" id="nrrepurpose-submit-status"></span>#',
            $body,
            'The new-job page must render an empty role="status" region for the submit state.',
        );
    }

    /** @return array<string, array{0: string}> */
    public static function renderedActions(): array
    {
        return ['list' => ['list'], 'new' => ['new'], 'plan' => ['plan']];
    }

    #[Test]
    #[DataProvider('renderedActions')]
    public function everyActionLoadsTheModuleStylesheet(string $action): void
    {
        self::assertMatchesRegularExpression(
            '#<link rel="stylesheet" href="[^"]*nr_repurpose/Resources/Public/Css/backend\.css(?:\?[^"]*)?"#',
            $this->renderAction($action),
        );
        self::assertFileExists(GeneralUtility::getFileAbsFileName('EXT:nr_repurpose/Resources/Public/Css/backend.css'));
    }

    #[Test]
    public function listActionCutsALongSourceToOneLineAndKeepsTheFullValue(): void
    {
        // After the demo's job 2: a URL of about 400 characters without a break opportunity. The
        // length sits in the path, since the page shows the URL without its query.
        $url = 'https://www.example.com/de-de/explorer/paris/' . str_repeat('Cj0KCQjw', 45);
        GeneralUtility::makeInstance(ConnectionPool::class)->getConnectionForTable('tx_nrrepurpose_domain_model_job')
            ->insert('tx_nrrepurpose_domain_model_job', ['pid' => 0, 'source_type' => 'url', 'source_value' => $url, 'status' => 'failed']);

        $body    = $this->renderAction('list');
        $escaped = htmlspecialchars($url, ENT_QUOTES | ENT_HTML5);

        self::assertStringContainsString('<table class="table table-striped table-hover" aria-labelledby="nrrepurpose-list-title">', $body);
        self::assertStringContainsString('<td class="col-responsive" title="' . $escaped . '">' . $escaped . '</td>', $body);
        self::assertMatchesRegularExpression('#<td class="col-control">\s*<a [^>]*class="btn btn-sm btn-default"#', $body);
    }

    #[Test]
    public function listActionDrawsANamedProgressBar(): void
    {
        $job = $this->insertJob(self::REPORT_URL, 'queued');

        $body = $this->renderAction('list');

        // A native <progress> (core v14 has no .progress CSS; the core element is @internal and unnamed):
        // it carries role, value, range and a per-row name itself; the percentage beside it is for sight only.
        self::assertMatchesRegularExpression(
            '~<div class="nrrepurpose-progress">\s*'
            . '<progress class="nrrepurpose-progress-track" max="100" value="0"\s+aria-label="Progress of job #' . $job . '"></progress>\s*'
            . '<span class="nrrepurpose-progress-value" aria-hidden="true">0%</span>~',
            $body,
        );
        self::assertStringNotContainsString('typo3-backend-progress-bar', $body);
    }

    #[Test]
    public function listActionShowsNoPagerWhenAllJobsFitOnOnePage(): void
    {
        for ($i = 0; $i < self::JOBS_PER_PAGE; ++$i) {
            $this->insertJob(self::REPORT_URL . '-' . $i, 'done');
        }

        $body = $this->renderAction('list');

        self::assertSame(self::JOBS_PER_PAGE, substr_count($body, '<td class="col-control">'));
        self::assertStringNotContainsString('class="pagination', $body);
    }

    #[Test]
    public function listActionPagesTheJobsWithTheCorePager(): void
    {
        for ($i = 0; $i < self::JOBS_PER_PAGE + 5; ++$i) {
            $this->insertJob(self::REPORT_URL . '-' . $i, 'done');
        }

        $first = $this->renderAction('list');
        self::assertSame(self::JOBS_PER_PAGE, substr_count($first, '<td class="col-control">'));
        self::assertMatchesRegularExpression('#<nav aria-labelledby="nrrepurpose-pagination">\s*<ul class="pagination">#', $first);
        self::assertMatchesRegularExpression('#<span id="nrrepurpose-pagination" class="page-link">\s*Records 1 - 25\s*<span class="visually-hidden">, Page 1 of 2</span>#', $first);
        // The next and last links carry an accessible name, not only an icon.
        self::assertMatchesRegularExpression('#<a class="page-link" href="[^"]*currentPage[^"]*=2[^"]*" aria-label="Next" title="Next">#', $first);
        // Core structure: the label and "of N" around the jump form, the form holding only the field.
        self::assertMatchesRegularExpression(
            '#<li class="page-item">\s*<span class="page-link">Page <form class="form-inline" data-global-event="submit" data-action-navigate="\$form=~s/\$value/" data-navigate-value="[^"]*currentPage=%24%5Bvalue%5D"[^>]*>'
            . '<input type="number" name="paginator-target-page" min="1" max="2" value="1" [^>]*aria-label="Go to page" /></form> of 2</span>\s*</li>#',
            $first,
        );

        $second = $this->renderAction('list', ['currentPage' => 2]);
        self::assertSame(5, substr_count($second, '<td class="col-control">'));
        self::assertMatchesRegularExpression('#<span id="nrrepurpose-pagination" class="page-link">\s*Records 26 - 30\s*<span class="visually-hidden">, Page 2 of 2</span>#', $second);
    }

    #[Test]
    public function listActionTreatsAPageBelowOneAsTheFirstPage(): void
    {
        $this->insertJob(self::REPORT_URL, 'done');

        self::assertSame(1, substr_count($this->renderAction('list', ['currentPage' => 0]), '<td class="col-control">'));
    }

    /**
     * A page number from the URL beyond the last page shows the last page. Extbase maps a numeric
     * string above PHP_INT_MAX to PHP_INT_MAX, and the core paginator multiplies the page number by
     * the page size before it clamps; on PHP 8.5 that float-to-int cast raises a warning, which the
     * debug preset (exceptionalErrors includes E_WARNING) turns into an exception.
     */
    #[Test]
    public function listActionShowsTheLastPageForAPageNumberTooLargeForAnInteger(): void
    {
        for ($i = 0; $i < self::JOBS_PER_PAGE + 5; ++$i) {
            $this->insertJob(self::REPORT_URL . '-' . $i, 'done');
        }

        $warnings = [];
        set_error_handler(static function (int $level, string $message) use (&$warnings): bool {
            $warnings[] = $message;

            return true;
        }, E_WARNING);
        try {
            $body = $this->renderAction('list', ['currentPage' => '99999999999999999999']);
        } finally {
            restore_error_handler();
        }

        self::assertSame([], $warnings);
        self::assertSame(5, substr_count($body, '<td class="col-control">'));
        self::assertMatchesRegularExpression('#<span id="nrrepurpose-pagination" class="page-link">\s*Records 26 - 30\s*<span class="visually-hidden">, Page 2 of 2</span>#', $body);
    }

    #[Test]
    public function listActionRunsTheSameNumberOfQueriesForOneJobAsForMoreThanAPage(): void
    {
        $one  = $this->countListQueries(1);
        $many = $this->countListQueries(40);

        self::assertGreaterThan(0, $one, 'The query counter recorded nothing: the driver middleware is not attached.');
        self::assertSame($one, $many, "The job list runs queries per row:\n" . implode("\n", QueryCountingMiddleware::$queries));
        // The paginator's two COUNTs, the page of jobs and the grouped artifact summaries.
        self::assertLessThanOrEqual(4, $many, implode("\n", QueryCountingMiddleware::$queries));
    }

    /** Renders the list over $jobs jobs of two artifacts each and returns the queries the action ran. */
    private function countListQueries(int $jobs): int
    {
        foreach (['tx_nrrepurpose_domain_model_job', 'tx_nrrepurpose_domain_model_artifact'] as $table) {
            GeneralUtility::makeInstance(ConnectionPool::class)->getConnectionForTable($table)->truncate($table);
        }

        for ($i = 0; $i < $jobs; ++$i) {
            $job = $this->insertJob(self::REPORT_URL . '-' . $i, 'done');
            $this->insertArtifact($job, ['type' => 'podcast']);
            $this->insertArtifact($job, ['type' => 'schaubild', 'status' => 'failed']);
        }

        $backendUser     = $this->setUpBackendUser(self::ADMIN);
        $GLOBALS['LANG'] = $this->get(LanguageServiceFactory::class)->createFromUserPreferences($backendUser);
        $request         = $this->createBackendRequest('list');
        $this->get(ConfigurationManagerInterface::class)->setRequest($request);
        $controller = $this->get(JobController::class);
        self::assertInstanceOf(JobController::class, $controller);
        // The persistence session caches mapped objects; a warm one would hide the per-row loads.
        $this->get(PersistenceManagerInterface::class)->clearState();

        QueryCountingMiddleware::$queries = [];
        $response                         = $controller->processRequest($request);
        self::assertSame(200, $response->getStatusCode());
        $body = (string) $response->getBody();
        $rows = min($jobs, self::JOBS_PER_PAGE);
        self::assertSame($rows, substr_count($body, '<td class="col-control">'));
        // Every row still shows its summaries: the finished podcast and the failed Schaubild.
        self::assertSame($rows, substr_count($body, '<span class="text-success" role="img" title="Podcast: Done"'));
        self::assertSame($rows, substr_count($body, '<span class="text-danger" role="img" title="Schaubild: Failed"'));

        // The backend session write-back varies between requests and has nothing to do with the list.
        // The identifier is quoted per platform: "be_sessions" on SQLite, `be_sessions` on MariaDB.
        QueryCountingMiddleware::$queries = array_values(array_filter(
            QueryCountingMiddleware::$queries,
            static fn (string $sql): bool => preg_match('/^UPDATE [`"]?be_sessions[`"]? /', $sql) !== 1,
        ));

        return count(QueryCountingMiddleware::$queries);
    }

    #[Test]
    public function showActionPutsAFailedArtifactIntoTheCoreErrorBoxAndBreaksLongValues(): void
    {
        $url = 'https://www.example.com/' . str_repeat('Cj0KCQjw', 45);
        $job = $this->insertJob($url, 'partially_done');
        GeneralUtility::makeInstance(ConnectionPool::class)->getConnectionForTable('tx_nrrepurpose_domain_model_artifact')
            ->insert('tx_nrrepurpose_domain_model_artifact', ['pid' => 0, 'job' => $job, 'type' => 'podcast', 'status' => 'failed', 'failure_reason' => 'guardrail', 'error_message' => 'TTS refused ' . $url]);

        $body    = $this->renderAction('show', ['job' => $job]);
        $escaped = htmlspecialchars($url, ENT_QUOTES | ENT_HTML5);

        self::assertStringContainsString('<dd class="col-sm-10 text-break">' . $escaped . '</dd>', $body);
        self::assertStringContainsString('<div class="card-body text-break">', $body);
        self::assertMatchesRegularExpression('#class="[^"]*\bcallout-danger\b.*?<span class="d-block text-break">TTS refused ' . preg_quote($escaped, '#') . '</span>#s', $body);
    }

    #[Test]
    public function showActionReloadsARunningJobWithANonceScript(): void
    {
        $job = $this->insertJob(self::REPORT_URL, 'queued');

        // The inline reload needs the nonce, or the backend CSP blocks it. Whether the template asks
        // for it with csp="true" rather than the deprecated useNonce is checked on the template
        // source (BackendViewMarkupTest): Fluid compiles a template once per process, so a
        // deprecation raised while parsing may never reach this test.
        self::assertMatchesRegularExpression(
            '#<script nonce="[^"]+">setTimeout\(\(\) => window\.location\.reload\(\), 5000\);</script>#',
            $this->renderAction('show', ['job' => $job]),
        );
    }

    /** @return array<string, array{0: string}> */
    public static function modulePages(): array
    {
        return ['list' => ['list'], 'new' => ['new'], 'show' => ['show'], 'plan' => ['plan']];
    }

    /**
     * Every page the module renders, filled like the demo (a queued, non-terminal job with a failed artifact,
     * a scheduled post): each <script> carries a src or a nonce, since the backend CSP silently
     * blocks any other; and the module body has no <style> element and no style attribute at all.
     * The backend CSP allows inline styles, so either would override
     * backend.css unseen by the stylesheet tests.
     */
    #[Test]
    #[DataProvider('modulePages')]
    public function modulePagesRenderNoRawScriptAndNoInlineStyle(string $action): void
    {
        $job = $this->insertJob(self::REPORT_URL, 'queued');
        GeneralUtility::makeInstance(ConnectionPool::class)->getConnectionForTable('tx_nrrepurpose_domain_model_artifact')
            ->insert('tx_nrrepurpose_domain_model_artifact', ['pid' => 0, 'job' => $job, 'type' => 'podcast', 'status' => 'failed', 'error_message' => 'TTS refused']);
        GeneralUtility::makeInstance(ConnectionPool::class)->getConnectionForTable('tx_nrrepurpose_domain_model_artifact')
            ->insert('tx_nrrepurpose_domain_model_artifact', [
                'pid'           => 0, 'job' => $job, 'type' => 'social_post', 'variant' => 'linkedin', 'status' => 'done', 'script_text' => 'Post',
                'review_status' => 'approved', 'publish_status' => 'scheduled', 'publish_at' => 1790000000,
            ]);

        $body = $this->renderAction($action, $action === 'show' ? ['job' => $job] : []);

        self::assertGreaterThan(0, preg_match_all('/<script\b[^>]*>/i', $body, $scripts));
        foreach ($scripts[0] as $tag) {
            self::assertMatchesRegularExpression('/\s(?:src|nonce)=/i', $tag, $action . ': ' . $tag);
        }

        // The rendered page read with the HTML5 parser TYPO3 core installs, so attribute spelling
        // (quotes, missing whitespace) cannot hide a style attribute from the check.
        $document   = (new HTML5(['disable_html_ns' => true]))->loadHTML($body);
        $moduleBody = null;
        foreach ($document->getElementsByTagName('div') as $div) {
            if (in_array('module-body', explode(' ', $div->getAttribute('class')), true)) {
                $moduleBody = $div;
                break;
            }
        }

        self::assertInstanceOf(DOMElement::class, $moduleBody, $action . ': module body not found');

        $styled = [];
        foreach ($moduleBody->getElementsByTagName('*') as $element) {
            if ($element->tagName === 'style' || $element->hasAttribute('style')) {
                $styled[] = '<' . $element->tagName . ' style="' . $element->getAttribute('style') . '">';
            }
        }

        self::assertSame([], $styled, $action . ': inline style in the module body');
    }

    #[Test]
    public function planActionCutsTheSourceOfAPostToOneLine(): void
    {
        $url = 'https://www.example.com/' . str_repeat('Cj0KCQjw', 45);
        $job = $this->insertJob($url, 'done');
        GeneralUtility::makeInstance(ConnectionPool::class)->getConnectionForTable('tx_nrrepurpose_domain_model_artifact')
            ->insert('tx_nrrepurpose_domain_model_artifact', [
                'pid'           => 0, 'job' => $job, 'type' => 'social_post', 'variant' => 'linkedin', 'status' => 'done', 'script_text' => 'Post',
                'review_status' => 'approved', 'publish_status' => 'failed', 'publish_at' => 1790000000, 'publish_error' => 'HTTP 500',
            ]);

        $body    = $this->renderAction('plan');
        $escaped = htmlspecialchars($url, ENT_QUOTES | ENT_HTML5);

        self::assertStringContainsString('<table class="table table-striped table-hover" data-role="plan" aria-labelledby="nrrepurpose-plan-title">', $body);
        self::assertStringContainsString('<td class="col-responsive" title="' . $escaped . '">', $body);
        self::assertStringContainsString('<span class="small text-break">HTTP 500</span>', $body);
    }

    #[Test]
    public function aRefusedReviewIsLoggedWithUserArtifactAndActionAndChangesNothing(): void
    {
        $job      = $this->insertJob(self::REPORT_URL, 'done');
        $artifact = $this->insertArtifact($job, ['type' => 'podcast']);

        $response = $this->dispatch('review', ['artifact' => $artifact, 'job' => $job, 'decision' => 'approved'], self::EDITOR, 'POST');

        $this->assertRedirectsToJob($response, $job);
        self::assertSame(
            [['You may not approve artifacts. An administrator grants "Approve artifacts" in the backend group.', ContextualFeedbackSeverity::ERROR]],
            $this->flashMessages(),
        );
        self::assertSame(['review_status' => '', 'reviewed_by' => 0, 'reviewed_at' => 0, 'publish_status' => '', 'publish_at' => 0], $this->reviewState($artifact));

        self::assertCount(1, RecordingLogWriter::$records);
        $record = RecordingLogWriter::$records[0];
        self::assertSame(LogLevel::WARNING, $record->getLevel());
        self::assertSame('Netresearch.NrRepurpose.Controller.JobController', $record->getComponent());
        self::assertSame(['action' => 'review', 'backendUser' => self::EDITOR, 'artifact' => $artifact, 'job' => $job], $record->getData());
    }

    /** @return array<string, array{0: string, 1: array<string, int|string>}> */
    public static function refusableSteps(): array
    {
        return [
            'schedule'   => ['schedule', ['publishAt' => '2026-10-01T09:30']],
            'unschedule' => ['unschedule', []],
        ];
    }

    /** @param array<string, int|string> $extra */
    #[Test]
    #[DataProvider('refusableSteps')]
    public function aRefusedSchedulingStepIsLoggedAndChangesNothing(string $action, array $extra): void
    {
        $job      = $this->insertJob(self::REPORT_URL, 'done');
        $artifact = $this->insertArtifact($job, ['type' => 'social_post', 'variant' => 'linkedin', 'review_status' => 'approved', 'publish_status' => 'scheduled', 'publish_at' => 1790000000]);

        $response = $this->dispatch($action, ['artifact' => $artifact, 'job' => $job] + $extra, self::EDITOR, 'POST');

        $this->assertRedirectsToJob($response, $job);
        self::assertSame(ContextualFeedbackSeverity::ERROR, $this->flashMessages()[0][1] ?? null);
        self::assertSame(['review_status' => 'approved', 'reviewed_by' => 0, 'reviewed_at' => 0, 'publish_status' => 'scheduled', 'publish_at' => 1790000000], $this->reviewState($artifact));
        self::assertCount(1, RecordingLogWriter::$records);
        self::assertSame(['action' => $action, 'backendUser' => self::EDITOR, 'artifact' => $artifact, 'job' => $job], RecordingLogWriter::$records[0]->getData());
    }

    /** @return array<string, array{0: int, 1: string, 2: string}> */
    public static function permittedDecisions(): array
    {
        return [
            'admin approves'    => [self::ADMIN, 'approved', 'The artifact is approved.'],
            'admin rejects'     => [self::ADMIN, 'rejected', 'The artifact is rejected.'],
            'reviewer approves' => [self::REVIEWER, 'approved', 'The artifact is approved.'],
            'reviewer rejects'  => [self::REVIEWER, 'rejected', 'The artifact is rejected.'],
        ];
    }

    #[Test]
    #[DataProvider('permittedDecisions')]
    public function aPermittedUserRecordsTheDecision(int $user, string $decision, string $message): void
    {
        $job      = $this->insertJob(self::REPORT_URL, 'done');
        $artifact = $this->insertArtifact($job, ['type' => 'podcast']);
        $before   = time();

        $response = $this->dispatch('review', ['artifact' => $artifact, 'job' => $job, 'decision' => $decision], $user, 'POST');

        $this->assertRedirectsToJob($response, $job);
        self::assertSame([[$message, ContextualFeedbackSeverity::OK]], $this->flashMessages());
        $state = $this->reviewState($artifact);
        self::assertSame($decision, $state['review_status']);
        self::assertSame($user, $state['reviewed_by']);
        self::assertGreaterThanOrEqual($before, $state['reviewed_at']);
        self::assertSame([], RecordingLogWriter::$records);
    }

    #[Test]
    public function aPermittedUserCannotSendTheOpenDecision(): void
    {
        $job      = $this->insertJob(self::REPORT_URL, 'done');
        $artifact = $this->insertArtifact($job, ['type' => 'podcast', 'review_status' => 'approved', 'reviewed_by' => 1, 'reviewed_at' => 1790000000]);

        // ReviewStatus::Open is the empty string; 'open' is no decision at all and neither may reset one.
        $response = $this->dispatch('review', ['artifact' => $artifact, 'job' => $job, 'decision' => 'open'], self::REVIEWER, 'POST');

        $this->assertRedirectsToJob($response, $job);
        self::assertSame([['Unknown review decision.', ContextualFeedbackSeverity::ERROR]], $this->flashMessages());
        self::assertSame(['review_status' => 'approved', 'reviewed_by' => 1, 'reviewed_at' => 1790000000, 'publish_status' => '', 'publish_at' => 0], $this->reviewState($artifact));
        self::assertSame([], RecordingLogWriter::$records);
    }

    #[Test]
    public function aUserWithoutThePermissionIsRefusedBeforeTheDecisionIsRead(): void
    {
        $job      = $this->insertJob(self::REPORT_URL, 'done');
        $artifact = $this->insertArtifact($job, ['type' => 'podcast']);

        $response = $this->dispatch('review', ['artifact' => $artifact, 'job' => $job, 'decision' => 'open'], self::EDITOR, 'POST');

        $this->assertRedirectsToJob($response, $job);
        self::assertSame(
            [['You may not approve artifacts. An administrator grants "Approve artifacts" in the backend group.', ContextualFeedbackSeverity::ERROR]],
            $this->flashMessages(),
        );
        self::assertSame(['review_status' => '', 'reviewed_by' => 0, 'reviewed_at' => 0, 'publish_status' => '', 'publish_at' => 0], $this->reviewState($artifact));
        self::assertCount(1, RecordingLogWriter::$records);
    }

    #[Test]
    public function scheduleActionPutsAnApprovedPostOnTheScheduleAtTheServerTime(): void
    {
        $job      = $this->insertJob(self::REPORT_URL, 'done');
        $artifact = $this->insertArtifact($job, ['type' => 'social_post', 'variant' => 'linkedin', 'review_status' => 'approved']);
        $expected = (new DateTimeImmutable('2026-10-01 09:30:00', new DateTimeZone(date_default_timezone_get())))->getTimestamp();

        $response = $this->dispatch('schedule', ['artifact' => $artifact, 'job' => $job, 'publishAt' => '2026-10-01T09:30'], self::REVIEWER, 'POST');

        $this->assertRedirectsToJob($response, $job);
        self::assertSame([['The post is scheduled.', ContextualFeedbackSeverity::OK]], $this->flashMessages());
        $state = $this->reviewState($artifact);
        self::assertSame('scheduled', $state['publish_status']);
        self::assertSame($expected, $state['publish_at']);
    }

    #[Test]
    public function scheduleActionRefusesAnUnparsableTime(): void
    {
        $job      = $this->insertJob(self::REPORT_URL, 'done');
        $artifact = $this->insertArtifact($job, ['type' => 'social_post', 'variant' => 'linkedin', 'review_status' => 'approved']);

        $response = $this->dispatch('schedule', ['artifact' => $artifact, 'job' => $job, 'publishAt' => 'tomorrow 9am'], self::REVIEWER, 'POST');

        $this->assertRedirectsToJob($response, $job);
        self::assertSame([['Enter a date and time for publishing.', ContextualFeedbackSeverity::ERROR]], $this->flashMessages());
        self::assertSame(['review_status' => 'approved', 'reviewed_by' => 0, 'reviewed_at' => 0, 'publish_status' => '', 'publish_at' => 0], $this->reviewState($artifact));
    }

    #[Test]
    public function unscheduleActionTakesThePostOffTheSchedule(): void
    {
        $job      = $this->insertJob(self::REPORT_URL, 'done');
        $artifact = $this->insertArtifact($job, ['type' => 'social_post', 'variant' => 'linkedin', 'review_status' => 'approved', 'publish_status' => 'scheduled', 'publish_at' => 1790000000]);

        $response = $this->dispatch('unschedule', ['artifact' => $artifact, 'job' => $job], self::REVIEWER, 'POST');

        $this->assertRedirectsToJob($response, $job);
        self::assertSame([['The post is no longer scheduled.', ContextualFeedbackSeverity::OK]], $this->flashMessages());
        $state = $this->reviewState($artifact);
        self::assertSame('', $state['publish_status']);
        self::assertSame(0, $state['publish_at']);
        self::assertSame('approved', $state['review_status']);
    }

    #[Test]
    public function showingTheResultViewToAUserWithoutThePermissionLogsNoRefusal(): void
    {
        // showAction asks the same permission for canReview; not being offered the buttons is no refusal.
        $job = $this->insertJob(self::REPORT_URL, 'done', self::EDITOR);
        $this->insertArtifact($job, ['type' => 'podcast']);

        self::assertSame(200, $this->dispatch('show', ['job' => $job], self::EDITOR)->getStatusCode());
        self::assertSame([], RecordingLogWriter::$records);
    }

    #[Test]
    public function listActionShowsAUserWithoutTheApprovePermissionOnlyTheJobsTheyCreated(): void
    {
        $this->insertJob('https://example.com/own-job-r7Q', 'done', self::EDITOR);
        $this->insertJob('https://example.com/other-job-k2W', 'done', self::REVIEWER);
        $this->insertJob('https://example.com/cli-job-m5Z', 'done');

        $body = (string) $this->dispatch('list', [], self::EDITOR)->getBody();

        self::assertStringContainsString('own-job-r7Q', $body);
        self::assertStringNotContainsString('other-job-k2W', $body);
        self::assertStringNotContainsString('cli-job-m5Z', $body);
    }

    /** @return array<string, array{int}> */
    public static function usersSeeingAllJobs(): array
    {
        return ['admin' => [self::ADMIN], 'reviewer' => [self::REVIEWER]];
    }

    #[Test]
    #[DataProvider('usersSeeingAllJobs')]
    public function listActionShowsAdministratorsAndReviewersEveryJob(int $user): void
    {
        $this->insertJob('https://example.com/editor-job-r7Q', 'done', self::EDITOR);
        $this->insertJob('https://example.com/cli-job-m5Z', 'done');

        $body = (string) $this->dispatch('list', [], $user)->getBody();

        self::assertStringContainsString('editor-job-r7Q', $body);
        self::assertStringContainsString('cli-job-m5Z', $body);
    }

    #[Test]
    public function showActionRefusesAJobTheUserDidNotCreateAndMayNotSee(): void
    {
        $job = $this->insertJob('https://example.com/other-job-k2W', 'done', self::REVIEWER);

        $response = $this->dispatch('show', ['job' => $job], self::EDITOR);

        self::assertSame(303, $response->getStatusCode());
        self::assertStringEndsWith('/module/web/nr-repurpose/Job/list', (string) parse_url($response->getHeaderLine('Location'), PHP_URL_PATH));
        self::assertStringNotContainsString('other-job-k2W', (string) $response->getBody());
        self::assertSame(ContextualFeedbackSeverity::ERROR, $this->flashMessages()[0][1] ?? null);
        self::assertCount(1, RecordingLogWriter::$records);
        self::assertSame(['backendUser' => self::EDITOR, 'job' => $job], RecordingLogWriter::$records[0]->getData());
    }

    #[Test]
    #[DataProvider('usersSeeingAllJobs')]
    public function showActionShowsAdministratorsAndReviewersAJobOfAnotherUser(int $user): void
    {
        $job = $this->insertJob('https://example.com/editor-job-r7Q', 'done', self::EDITOR);

        $response = $this->dispatch('show', ['job' => $job], $user);

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('editor-job-r7Q', (string) $response->getBody());
    }

    #[Test]
    public function planActionShowsAUserWithoutTheApprovePermissionOnlyThePostsOfTheirJobs(): void
    {
        foreach (['own-job-r7Q' => self::EDITOR, 'other-job-k2W' => self::REVIEWER] as $path => $owner) {
            $this->insertArtifact($this->insertJob('https://example.com/' . $path, 'done', $owner), [
                'type' => 'social_post', 'variant' => 'linkedin', 'script_text' => 'Post', 'review_status' => 'approved', 'publish_status' => 'scheduled', 'publish_at' => 1790000000,
            ]);
        }

        $editor   = (string) $this->dispatch('plan', [], self::EDITOR)->getBody();
        $reviewer = (string) $this->dispatch('plan', [], self::REVIEWER)->getBody();

        self::assertStringContainsString('own-job-r7Q', $editor);
        self::assertStringNotContainsString('other-job-k2W', $editor);
        self::assertStringContainsString('own-job-r7Q', $reviewer);
        self::assertStringContainsString('other-job-k2W', $reviewer);
    }

    /** @return array<string, array{string}> */
    public static function pagesShowingTheSource(): array
    {
        return ['list' => ['list'], 'show' => ['show'], 'plan' => ['plan']];
    }

    /**
     * Every module user sees the job list, the result view and the publishing plan. They
     * show the source URL without user name, password, query and fragment; the job keeps
     * it as entered for the fetch, and the record form of the List module shows it whole.
     */
    #[Test]
    #[DataProvider('pagesShowingTheSource')]
    public function aPageShowsTheSourceUrlWithoutCredentialsOrQuery(string $action): void
    {
        // Distinctive values: the backend page itself carries words such as "secret" (nr-vault's modules).
        $job = $this->insertJob('https://jdoe:s3cr3tPw@example.com/doc.pdf?token=t0k3nXyz#fragQ7', 'done');
        GeneralUtility::makeInstance(ConnectionPool::class)->getConnectionForTable('tx_nrrepurpose_domain_model_artifact')
            ->insert('tx_nrrepurpose_domain_model_artifact', [
                'pid'           => 0, 'job' => $job, 'type' => 'social_post', 'variant' => 'linkedin', 'status' => 'done', 'script_text' => 'Post',
                'review_status' => 'approved', 'publish_status' => 'scheduled', 'publish_at' => 1790000000,
            ]);

        $body = $this->renderAction($action, $action === 'show' ? ['job' => $job] : []);

        self::assertStringContainsString('https://example.com/doc.pdf', $body);
        foreach (['s3cr3tPw', 't0k3nXyz', 'jdoe', 'fragQ7'] as $leak) {
            self::assertStringNotContainsString($leak, $body);
        }
    }

    private function insertJob(string $url, string $status, int $owner = 0): int
    {
        $connection = GeneralUtility::makeInstance(ConnectionPool::class)->getConnectionForTable('tx_nrrepurpose_domain_model_job');
        $connection->insert('tx_nrrepurpose_domain_model_job', ['pid' => 0, 'source_type' => 'url', 'source_value' => $url, 'status' => $status, 'be_user' => $owner]);

        return (int) $connection->lastInsertId();
    }

    /**
     * The form's arguments as Extbase accepts them: $newJob carries the properties the form's
     * trusted-properties token names, the pickers are plain request arguments.
     *
     * @param array<string, string> $properties
     *
     * @return array<string, mixed>
     */
    private function newJobArguments(string $sourceType, array $properties = []): array
    {
        $names = array_map(
            static fn (string $name): string => sprintf('newJob[%s]', $name),
            ['sourceType', 'sourceValue', 'theme', 'wantPodcast', 'wantFaq'],
        );

        return [
            'newJob'              => ['sourceType' => $sourceType, 'sourceValue' => ''] + $properties,
            '__trustedProperties' => $this->get(MvcPropertyMappingConfigurationService::class)->generateTrustedPropertiesToken($names, ''),
        ];
    }

    private function createSite(): void
    {
        $this->get(SiteWriter::class)->createNewBasicSite('main', 1, 'https://www.example.org/');
    }

    private function selectedValue(DOMDocument $document, string $id): string
    {
        $options = $this->xpath($document, sprintf('//select[@id="%s"]/option[@selected]', $id));
        self::assertCount(1, $options, $id);

        return $options[0]->getAttribute('value');
    }

    /** @param array<string, int|string> $fields */
    private function insertSourceJob(array $fields): int
    {
        $connection = GeneralUtility::makeInstance(ConnectionPool::class)->getConnectionForTable('tx_nrrepurpose_domain_model_job');
        $connection->insert('tx_nrrepurpose_domain_model_job', $fields + ['pid' => 0, 'status' => 'done']);

        return (int) $connection->lastInsertId();
    }

    private function jobCount(): int
    {
        return GeneralUtility::makeInstance(ConnectionPool::class)
            ->getConnectionForTable('tx_nrrepurpose_domain_model_job')
            ->count('uid', 'tx_nrrepurpose_domain_model_job', []);
    }

    private function parse(string $body): DOMDocument
    {
        return (new HTML5(['disable_html_ns' => true]))->loadHTML($body);
    }

    private function element(DOMDocument $document, string $id): DOMElement
    {
        $elements = $this->xpath($document, sprintf('//*[@id="%s"]', $id));
        self::assertCount(1, $elements, $id);

        return $elements[0];
    }

    /** @return list<DOMElement> */
    private function xpath(DOMDocument $document, string $query): array
    {
        $nodes = (new DOMXPath($document))->query($query);
        self::assertNotFalse($nodes);

        return array_values(array_filter(iterator_to_array($nodes), static fn (mixed $node): bool => $node instanceof DOMElement));
    }

    private function renderNewAction(): string
    {
        return $this->renderAction('new');
    }

    /**
     * @param array<string, mixed>  $arguments
     * @param array<string, string> $queryParams
     */
    private function renderAction(string $action, array $arguments = [], array $queryParams = []): string
    {
        $response = $this->dispatch($action, $arguments, self::ADMIN, 'GET', $queryParams);
        self::assertSame(200, $response->getStatusCode());

        return (string) $response->getBody();
    }

    /**
     * @param array<string, mixed>  $arguments
     * @param array<string, string> $queryParams
     */
    private function dispatch(string $action, array $arguments = [], int $userUid = self::ADMIN, string $method = 'GET', array $queryParams = []): ResponseInterface
    {
        $backendUser     = $this->setUpBackendUser($userUid);
        $GLOBALS['LANG'] = $this->get(LanguageServiceFactory::class)->createFromUserPreferences($backendUser);

        $request = $this->createBackendRequest($action, $arguments, $method, $queryParams);
        // Extbase reads its configuration while the controller is built, so the
        // ConfigurationManager needs the request before the container hands it out.
        $this->get(ConfigurationManagerInterface::class)->setRequest($request);

        $controller = $this->get(JobController::class);
        self::assertInstanceOf(JobController::class, $controller);

        return $controller->processRequest($request);
    }

    /** @param array<string, int|string> $fields */
    private function insertArtifact(int $job, array $fields): int
    {
        $connection = GeneralUtility::makeInstance(ConnectionPool::class)->getConnectionForTable('tx_nrrepurpose_domain_model_artifact');
        $connection->insert('tx_nrrepurpose_domain_model_artifact', $fields + ['pid' => 0, 'job' => $job, 'status' => 'done']);

        return (int) $connection->lastInsertId();
    }

    /** @return array{review_status: string, reviewed_by: int, reviewed_at: int, publish_status: string, publish_at: int} */
    private function reviewState(int $artifact): array
    {
        $row = GeneralUtility::makeInstance(ConnectionPool::class)->getConnectionForTable('tx_nrrepurpose_domain_model_artifact')
            ->select(['review_status', 'reviewed_by', 'reviewed_at', 'publish_status', 'publish_at'], 'tx_nrrepurpose_domain_model_artifact', ['uid' => $artifact])
            ->fetchAssociative();
        self::assertIsArray($row);

        return [
            'review_status'  => (string) $row['review_status'],
            'reviewed_by'    => (int) $row['reviewed_by'],
            'reviewed_at'    => (int) $row['reviewed_at'],
            'publish_status' => (string) $row['publish_status'],
            'publish_at'     => (int) $row['publish_at'],
        ];
    }

    /**
     * The flash messages the action queued for the module, as [text, severity].
     *
     * @return list<array{0: string, 1: ContextualFeedbackSeverity}>
     */
    private function flashMessages(): array
    {
        $identifier = 'extbase.flashmessages.' . $this->get(ExtensionService::class)->getPluginNamespace('NrRepurpose', 'web_nrrepurpose');

        return array_map(
            static fn (FlashMessage $message): array => [$message->getMessage(), $message->getSeverity()],
            $this->get(FlashMessageService::class)->getMessageQueueByIdentifier($identifier)->getAllMessages(),
        );
    }

    /** A 303 back to the job's result view, the route Extbase builds for action "show". */
    private function assertRedirectsToJob(ResponseInterface $response, int $job): void
    {
        self::assertSame(303, $response->getStatusCode());
        $location = $response->getHeaderLine('Location');
        self::assertStringEndsWith('/module/web/nr-repurpose/Job/show', (string) parse_url($location, PHP_URL_PATH));
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        self::assertSame((string) $job, $query['job'] ?? null);
    }

    /**
     * @param array<string, mixed>  $arguments
     * @param array<string, string> $queryParams
     */
    private function createBackendRequest(string $action, array $arguments = [], string $method = 'GET', array $queryParams = []): ExtbaseRequest
    {
        $extbaseParameters = new ExtbaseRequestParameters(JobController::class);
        $extbaseParameters->setPluginName('web_nrrepurpose');
        $extbaseParameters->setControllerExtensionName('NrRepurpose');
        $extbaseParameters->setControllerName('Job');
        $extbaseParameters->setControllerActionName($action);
        $extbaseParameters->setFormat('html');
        foreach ($arguments as $name => $value) {
            $extbaseParameters->setArgument($name, $value);
        }

        $route = $this->get(Router::class)->getRoute('web_nrrepurpose');

        $serverRequest = (new ServerRequest('https://typo3-testing.local/typo3/module/web/nr-repurpose', $method))
            ->withQueryParams($queryParams)
            ->withAttribute('applicationType', SystemEnvironmentBuilder::REQUESTTYPE_BE)
            ->withAttribute('route', $route)
            ->withAttribute('module', $route->getOption('module'))
            ->withAttribute('nonce', new ConsumableNonce())
            ->withAttribute('extbase', $extbaseParameters);
        $serverRequest            = $serverRequest->withAttribute('normalizedParams', NormalizedParams::createFromRequest($serverRequest));
        $GLOBALS['TYPO3_REQUEST'] = $serverRequest;

        return new ExtbaseRequest($serverRequest);
    }
}
