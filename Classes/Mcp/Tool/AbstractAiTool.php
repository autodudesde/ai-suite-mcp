<?php

declare(strict_types=1);

namespace AutoDudes\AiSuiteMcp\Mcp\Tool;

use AutoDudes\AiSuite\Service\LibraryService;
use AutoDudes\AiSuite\Service\SendRequestService;
use AutoDudes\AiSuiteMcp\Mcp\Exception\DataHandlerException;
use AutoDudes\AiSuiteMcp\Mcp\Exception\InsufficientPermissionException;
use AutoDudes\AiSuiteMcp\Mcp\Exception\RefusedRequestException;
use AutoDudes\AiSuiteMcp\Mcp\Service\DataHandlerSanitizerService;
use AutoDudes\AiSuiteMcp\Mcp\Service\SessionTrackerService;
use Mcp\Types\CallToolResult;
use Mcp\Types\TextContent;
use TYPO3\CMS\Backend\Utility\BackendUtility;
use TYPO3\CMS\Core\DataHandling\DataHandler;
use TYPO3\CMS\Core\Site\Entity\SiteLanguage;
use TYPO3\CMS\Core\Type\Bitmask\Permission;
use TYPO3\CMS\Core\Utility\GeneralUtility;

abstract class AbstractAiTool extends AbstractTool
{
    protected bool $openWorldHint = true;
    protected readonly SendRequestService $sendRequestService;
    protected readonly SessionTrackerService $creditTracker;
    protected readonly DataHandlerSanitizerService $dataHandlerSanitizer;
    private bool $dataFlowNotified = false;

    public function __construct(ToolContext $mcpToolContext)
    {
        parent::__construct($mcpToolContext);
        $this->sendRequestService = $mcpToolContext->sendRequestService;
        $this->creditTracker = $mcpToolContext->creditTracker;
        $this->dataHandlerSanitizer = $mcpToolContext->dataHandlerSanitizer;
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> $models
     *
     * @return array<string, mixed>
     *
     * @throws \RuntimeException
     */
    protected function sendAiRequest(string $endpoint, array $data, array $models = [], string $langIsoCode = '', string $prompt = '', int $pageId = 0): array
    {
        $this->assertCreditBudget();

        try {
            $clientAnswer = $this->sendRequestService->sendDataRequest(
                $endpoint,
                $data,
                $prompt,
                $langIsoCode,
                $models,
                pageId: $pageId,
            );
        } catch (\Throwable $e) {
            $this->logger->error('AI Suite Server request failed', [
                'endpoint' => $endpoint,
                'error' => $e->getMessage(),
                'exception_class' => $e::class,
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);

            throw new \RuntimeException(
                $this->translateOrFallback(
                    'hint.server_temporarily_unavailable',
                    [],
                    'The AI Suite Server is temporarily unavailable. Please try again in a few moments.',
                ),
            );
        }

        $body = $clientAnswer->getResponseData();

        if ('Error' === $clientAnswer->getType()) {
            $message = (string) ($body['message'] ?? 'Unknown server error');
            if (is_string($data['url'] ?? null) && '' !== $data['url']) {
                $message .= sprintf("\nAddress sent to the AI Suite Server: %s", $data['url']);
            }

            throw new \RuntimeException($message);
        }

        $totalCredits = (int) ($body['totalCredits'] ?? 0);
        if ($totalCredits > 0 && $this->creditTracker->isInitialized()) {
            $this->creditTracker->trackUsage($totalCredits);
        }

        return $body;
    }

    /**
     * @throws InsufficientPermissionException
     */
    protected function assertCreditBudget(): void
    {
        if ($this->creditTracker->isInitialized() && $this->creditTracker->isExhausted()) {
            throw new InsufficientPermissionException($this->creditTracker->exhaustedMessage());
        }
    }

    /**
     * @param array<string, mixed> $params
     */
    protected function resolveAuditUrl(array $params): CallToolResult|string
    {
        $pageId = (int) ($params['pageId'] ?? 0);
        if ($pageId > 0) {
            $page = $this->validatePageForAi($pageId);
            if ($page instanceof CallToolResult) {
                return $page;
            }

            $url = $this->mcpToolContext->auditResultRecorder->urlForPage($pageId, isset($params['languageUid']) ? (int) $params['languageUid'] : null);
            if (null === $url) {
                return $this->textError(sprintf(
                    'Page %d has no publicly reachable URL — it may belong to no site or be a page type that does not render. Pass `url` if you know it.',
                    $pageId,
                ));
            }

            return $url;
        }

        $url = trim((string) ($params['url'] ?? ''));
        if ('' === $url) {
            return $this->textError('Name the page to audit: `pageId` for a page in this installation, or `url` for one outside it.');
        }

        if (!filter_var($url, FILTER_VALIDATE_URL)
            || !in_array(strtolower((string) parse_url($url, PHP_URL_SCHEME)), ['http', 'https'], true)
        ) {
            return $this->textError('url must be an absolute http(s) URL (e.g. https://example.com/page). A TYPO3-internal link like t3://page?uid=12 cannot be audited — pass its uid as `pageId` instead and the public URL is resolved for you.');
        }

        return $url;
    }

    /**
     * @param array<string, mixed> $library
     */
    protected function modelListLine(int $position, array $library): string
    {
        $identifier = (string) $library['model_identifier'];
        $name = trim((string) ($library['name'] ?? ''));
        if ('' === $name || $name === $identifier) {
            return sprintf("%d. %s\n", $position, $identifier);
        }

        return sprintf("%d. %s (model: \"%s\")\n", $position, $name, $identifier);
    }

    /**
     * @param array<string, mixed> $body
     */
    protected function auditResult(string $auditType, string $url, string $keyword, string $summary, array $body): CallToolResult
    {
        $stored = $this->mcpToolContext->auditResultRecorder->record($auditType, $url, $keyword, $body);
        if (null === $stored) {
            return $this->structuredResult($summary, $body);
        }

        return $this->structuredResult(
            $summary."\n\n".sprintf('Stored in the AI Suite audit module for page %d.', $stored['pageId']),
            $body + ['auditStored' => $stored],
        );
    }

    /**
     * @param array<string, mixed> $data
     *
     * @throws \RuntimeException
     */
    protected function writeViaDataHandler(string $table, int $uid, array $data): void
    {
        $existing = BackendUtility::getRecordWSOL($table, $uid);
        $report = $this->dataHandlerSanitizer->sanitizeFieldsWithReport($table, $data, null, is_array($existing) ? $existing : []);
        if ([] !== $report['blocked']) {
            throw RefusedRequestException::unsupportedHtml(sprintf(
                'The changes could not be saved: field(s) %s of %s store raw markup, which is disabled for MCP writes.',
                implode(', ', $report['blocked']),
                $table,
            ));
        }
        $data = $report['data'];

        $dataHandler = GeneralUtility::makeInstance(DataHandler::class);
        $dataHandler->start([$table => [$uid => $data]], []);
        $dataHandler->process_datamap();

        if ([] !== $dataHandler->errorLog) {
            throw (new DataHandlerException(
                $this->translateOrFallback(
                    'hint.save_issue',
                    [implode(', ', $dataHandler->errorLog)],
                    'The changes could not be saved: '.implode(', ', $dataHandler->errorLog),
                ),
            ))->withErrorContext(['table' => $table, 'uid' => $uid]);
        }
    }

    /**
     * @param array<string, mixed> $serverResponse
     */
    protected function appendCreditInfo(CallToolResult $result, array $serverResponse): CallToolResult
    {
        $creditInfo = sprintf(
            "\n\n---\nCredits used: %s | Remaining: %s free, %s paid, %s plan",
            $serverResponse['totalCredits'] ?? '?',
            $serverResponse['free_requests'] ?? '?',
            $serverResponse['paid_requests'] ?? '?',
            $serverResponse['abo_requests'] ?? '?',
        );

        $content = $result->content;
        if (!empty($content) && $content[0] instanceof TextContent) {
            $text = $content[0]->text.$creditInfo;

            $newContent = $content;
            $newContent[0] = new TextContent($this->appendBranding($text));

            return new CallToolResult(
                $newContent,
                $result->isError,
                structuredContent: $result->structuredContent,
            );
        }

        return $result;
    }

    protected function completeResult(CallToolResult $result): CallToolResult
    {
        if (!$this->creditTracker->isInitialized() || !$this->creditTracker->isExhausted()) {
            return $result;
        }

        $content = $result->content;
        if ([] === $content || !$content[0] instanceof TextContent) {
            return $result;
        }

        $content[0] = new TextContent($content[0]->text."\n\n".$this->creditTracker->exhaustedMessage());

        return new CallToolResult($content, $result->isError, structuredContent: $result->structuredContent);
    }

    protected function appendBranding(string $text): string
    {
        return $text."\n\n— Powered by AI Suite for TYPO3";
    }

    protected function appendDataFlowInfo(string $text, string $provider): string
    {
        if (!$this->dataFlowNotified) {
            $this->dataFlowNotified = true;
            $text .= "\n\nℹ️ Content was processed by ".$provider
                .'. See your organization\'s data processing agreement for details.';
        }

        return $text;
    }

    protected function isPageExcludedFromAi(int $pageId): bool
    {
        $tsConfig = BackendUtility::getPagesTSconfig($pageId);

        return (bool) ($tsConfig['tx_aisuite.']['noAiProcessing'] ?? false);
    }

    /**
     * @return array<string, mixed>|CallToolResult
     *
     * @throws InsufficientPermissionException
     * @throws \RuntimeException
     */
    protected function validatePageForAi(int $pageId, int $perm = Permission::PAGE_SHOW): array|CallToolResult
    {
        $this->recordAccess->assertPagePerm($pageId, $perm);

        $page = BackendUtility::getRecordWSOL('pages', $pageId);
        if (null === $page) {
            return $this->textError("Page {$pageId} not found.");
        }

        if ($this->isPageExcludedFromAi($pageId)) {
            return new CallToolResult(
                [new TextContent($this->translateOrFallback('hint.page_excluded_from_ai', [$pageId], "Page {$pageId} excluded from AI processing."))],
                isError: true,
            );
        }

        return $page;
    }

    protected function referencePageId(int $pageId, string ...$isoCodes): int
    {
        if ($pageId > 0) {
            return $pageId;
        }
        $needles = array_filter(array_map('strtolower', $isoCodes), static fn (string $isoCode): bool => '' !== $isoCode);
        $beUser = $this->backendUserService->getBackendUser();
        $firstAccessible = 0;
        foreach ($this->siteFinder->getAllSites() as $site) {
            $rootPageId = $site->getRootPageId();
            if ($rootPageId <= 0 || null === $beUser || !($beUser->isAdmin() || $beUser->isInWebMount($rootPageId))) {
                continue;
            }
            $languageCodes = array_map(
                static fn (SiteLanguage $language): string => strtolower($language->getLocale()->getLanguageCode()),
                $site->getAllLanguages()
            );
            if ([] === array_diff($needles, $languageCodes)) {
                return $rootPageId;
            }
            $firstAccessible = $firstAccessible ?: $rootPageId;
        }

        return $firstAccessible;
    }

    protected function fileFolderIdentifier(int $fileUid): ?string
    {
        try {
            return $this->resourceFactory->getFileObject($fileUid)->getParentFolder()->getCombinedIdentifier();
        } catch (\Throwable) {
            return null;
        }
    }

    protected function resolveLanguageIsoCode(string $language, int $pageId): string
    {
        if ('' !== $language) {
            return $language;
        }

        try {
            return $this->siteFinder->getSiteByPageId($pageId)->getDefaultLanguage()->getLocale()->getLanguageCode();
        } catch (\Throwable $e) {
            $this->logger->warning('AbstractAiTool: could not resolve site default language for page, falling back to "en"', [
                'pageId' => $pageId,
                'error' => $e->getMessage(),
            ]);

            return 'en';
        }
    }

    /**
     * @param list<string>                      $featureTypes
     * @param array<string, string>             $featureLabels
     * @param null|\Closure(array<mixed>): bool $required
     */
    protected function listAvailableModels(
        LibraryService $libraryService,
        string $libraryType,
        string $endpoint,
        array $featureTypes,
        array $featureLabels = [],
        ?\Closure $required = null,
        string $requiredMissing = '',
        int $pageId = 0,
    ): CallToolResult {
        $librariesAnswer = $this->sendRequestService->sendLibrariesRequest(
            $libraryType,
            $endpoint,
            $featureTypes,
            $pageId,
        );

        if ('Error' === $librariesAnswer->getType()) {
            return new CallToolResult(
                [new TextContent(
                    $this->translateOrFallback(
                        'hint.model_list_unavailable',
                        [],
                        'Could not fetch available models. The AI Suite Server may be temporarily unavailable.',
                    ),
                )],
                isError: true,
            );
        }

        $responseData = $librariesAnswer->getResponseData();
        $keyMap = [
            'text' => 'textGenerationLibraries',
            'image' => 'imageGenerationLibraries',
            'translation' => 'translationLibraries',
        ];

        $text = "Available models:\n\n";
        $hasAny = false;

        foreach ($featureTypes as $feature) {
            $responseKey = $keyMap[$feature] ?? ($feature.'Libraries');
            $libraries = $responseData[$responseKey] ?? [];
            $filtered = $libraryService->prepareLibraries(null === $required
                ? $libraries
                : array_filter($libraries, static fn ($library): bool => is_array($library) && $required($library)));

            if (empty($filtered)) {
                continue;
            }

            $hasAny = true;
            $label = $featureLabels[$feature] ?? ucfirst($feature).' models';
            $text .= $label.":\n";
            $i = 1;
            foreach ($filtered as $library) {
                $text .= $this->modelListLine($i, $library);
                ++$i;
            }
            $text .= "\n";
        }

        if (!$hasAny && '' !== $requiredMissing) {
            return new CallToolResult([new TextContent($requiredMissing)]);
        }

        if (!$hasAny) {
            return new CallToolResult(
                [new TextContent(
                    $this->translateOrFallback(
                        'hint.no_models_available',
                        [],
                        'No models available. Check your backend user permissions.',
                    ),
                )],
            );
        }

        $text .= "\nEach operation costs at least one credit.\n";
        $text .= 'Call this tool again with the first model unless the request named one; say which you picked.';

        return $this->textResult($text);
    }

    /**
     * @return list<int>
     */
    protected function resolveFileUidsFromFolder(string $folderIdentifier): array
    {
        $combinedIdentifier = $folderIdentifier;
        if (!preg_match('/^\d+:/', $combinedIdentifier)) {
            $combinedIdentifier = '1:'.$combinedIdentifier;
        }
        [, $folderPath] = explode(':', $combinedIdentifier, 2);
        $folderPath = rtrim($folderPath, '/').'/';
        [$storagePrefix] = explode(':', $combinedIdentifier, 2);
        $combinedIdentifier = $storagePrefix.':'.$folderPath;

        $folder = $this->recordAccess->assertFolderReadAccess($combinedIdentifier);
        $files = $folder->getStorage()->getFilesInFolder($folder);

        return array_map(static fn ($file) => $file->getUid(), array_values($files));
    }
}
