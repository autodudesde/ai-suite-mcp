<?php

declare(strict_types=1);

namespace AutoDudes\AiSuiteMcp\Mcp\Tool\Workflow;

use AutoDudes\AiSuite\Domain\Repository\BackgroundTaskRepository;
use AutoDudes\AiSuite\Enumeration\GenerationLibraryEnumeration;
use AutoDudes\AiSuite\Service\LibraryService;
use AutoDudes\AiSuite\Service\MetadataService;
use AutoDudes\AiSuite\Service\UuidService;
use AutoDudes\AiSuite\Service\WorkflowProcessingService;
use AutoDudes\AiSuiteMcp\Mcp\Exception\InsufficientPermissionException;
use AutoDudes\AiSuiteMcp\Mcp\Tool\AbstractAiTool;
use AutoDudes\AiSuiteMcp\Mcp\Tool\ToolContext;
use AutoDudes\AiSuiteMcp\Mcp\Tool\Workflow\Trait\FolderFileSelectionTrait;
use AutoDudes\AiSuiteMcp\Mcp\Utility\DescriptionSnippets;
use Mcp\Types\CallToolResult;
use Mcp\Types\TextContent;
use TYPO3\CMS\Core\Resource\File;

class BatchGenerateFileMetadataTool extends AbstractAiTool
{
    use FolderFileSelectionTrait;

    protected ?string $requiredScope = 'mcp:workflow';

    public function __construct(
        ToolContext $mcpToolContext,
        private readonly LibraryService $libraryService,
        private readonly UuidService $uuidService,
        private readonly WorkflowProcessingService $workflowProcessingService,
        private readonly BackgroundTaskRepository $backgroundTaskRepository,
    ) {
        parent::__construct($mcpToolContext);
    }

    public function getName(): string
    {
        return 'batchGenerateFileMetadata';
    }

    public function getDescription(): string
    {
        return 'Generate file metadata (alt text, title, description) with an external AI model (costs credits), '
            .'for files given by UID or for every file in the given FAL folders. '
            .DescriptionSnippets::BATCH_ASYNC;
    }

    public function getSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'fileUids' => [
                    'type' => 'array',
                    'items' => ['type' => 'integer'],
                    'description' => 'sys_file UIDs to generate metadata for. Alternative to folderIdentifiers; give one of the two.',
                ],
                'folderIdentifiers' => self::folderIdentifiersSchemaProperty(),
                'fields' => [
                    'type' => 'array',
                    'items' => ['type' => 'string'],
                    'default' => ['alternative', 'title'],
                    'description' => 'Metadata fields to generate: alternative (alt text), title, description.',
                ],
                'model' => ['type' => 'string', 'description' => 'AI model identifier (e.g. Vision). Omit to list available models.'],
                'language' => ['type' => 'string', 'description' => 'ISO language code (e.g. de, en). Defaults to the site default language.'],
                'prompt' => ['type' => 'string', 'description' => 'Own instruction for the generation. Replaces the predefined instruction of the field, so it has to state the wanted length and style itself. Omit to keep the predefined one.'],
            ],
        ];
    }

    protected function validatePermissions(): void
    {
        parent::validatePermissions();
        $this->permissionService->validateFeatureScope('mcp:generate');
    }

    protected function doExecute(array $params): CallToolResult
    {
        $params = $this->withFilesFromFolders($params);
        if ($params instanceof CallToolResult) {
            return $params;
        }

        $fileUids = $params['fileUids'] ?? [];
        $model = (string) ($params['model'] ?? '');
        $fields = $params['fields'] ?? ['alternative', 'title'];
        $langIsoCode = $this->resolveLanguageIsoCode((string) ($params['language'] ?? ''), $this->referencePageId(0));

        if (empty($fileUids)) {
            return $this->textError('Give fileUids or folderIdentifiers — one of the two, non-empty.');
        }

        if ('' === $model) {
            $fileCount = count($fileUids);
            $text = sprintf("## Generate file metadata for %s\n\n", $this->outputFormatter->countOf($fileCount, 'file'));

            $text .= "**Option 1 — Async (recommended):**\n";
            $text .= "  An external AI model (e.g. Vision) processes all files simultaneously in the background.\n";
            $text .= "  ⚡ You can continue working while the server generates — no waiting.\n\n";

            $text .= "**Option 2 — Sequential:**\n";
            $text .= "  You describe each image yourself and write metadata manually.\n";
            $text .= "  ⏱ Takes longer — you must process each file one by one.\n\n";

            $text .= "### Available models for Option 1:\n\n";

            $modelsResult = $this->listAvailableModels(
                $this->libraryService,
                GenerationLibraryEnumeration::METADATA,
                'createMetadata',
                ['text'],
                ['text' => 'AI models for file metadata generation'],
                static fn (array $library): bool => LibraryService::isVisionLibrary($library),
                $this->translateOrFallback(
                    'hint.no_vision_model_batch',
                    [],
                    'No vision model is available, so Option 1 is not possible: file metadata needs a model that can see the image. Use Option 2, or ask an administrator to grant a vision model to your backend group.',
                ),
            );

            foreach ($modelsResult->content as $content) {
                if ($content instanceof TextContent) {
                    $text .= $content->text;
                }
            }
            $text .= "\n\nPick Option 1 unless the caller asked to wait for the result, name the model you chose in one line, and call this tool again with it.";

            return $this->textResult($text);
        }

        $this->permissionService->validateModelAccess($model);

        $workflowDataFiles = [];
        $skipped = [];

        foreach ($fileUids as $fileUid) {
            $fileUid = (int) $fileUid;

            try {
                $file = $this->recordAccess->assertFileReadAccess($fileUid);
            } catch (InsufficientPermissionException $e) {
                $this->logger->warning('BatchGenerateFileMetadata: skipping file — insufficient permission', [
                    'fileUid' => $fileUid,
                    'reason' => $e->getMessage(),
                ]);
                $skipped[] = $fileUid;

                continue;
            } catch (\RuntimeException $e) {
                $this->logger->warning('BatchGenerateFileMetadata: skipping file — file not found', [
                    'fileUid' => $fileUid,
                    'reason' => $e->getMessage(),
                ]);
                $skipped[] = $fileUid;

                continue;
            }

            try {
                if (!$file instanceof File) {
                    $skipped[] = $fileUid;

                    continue;
                }

                if (!\in_array($file->getMimeType(), MetadataService::SUPPORTED_IMAGE_MIME_TYPES, true)) {
                    $skipped[] = $fileUid;

                    continue;
                }

                $metaData = $file->getMetaData()->get();
                $fileMetadataUid = (int) ($metaData['uid'] ?? 0);
                if (0 === $fileMetadataUid) {
                    $skipped[] = $fileUid;

                    continue;
                }

                $entry = ['mode' => ''];
                foreach ($fields as $field) {
                    $entry[(string) $field] = '';
                }
                $workflowDataFiles[$fileMetadataUid] = $entry;
            } catch (\Throwable $e) {
                $this->logger->error('BatchGenerateFileMetadata: skipping file', ['fileUid' => $fileUid, 'error' => $e->getMessage()]);
                $skipped[] = $fileUid;
            }
        }

        if (empty($workflowDataFiles)) {
            return $this->textError('No valid files found to process.');
        }

        $this->assertCreditBudget();
        $parentUuid = $this->uuidService->generateUuid();
        $languageParts = [strtoupper($langIsoCode), (string) 0];

        $allFailedFiles = [];

        foreach ($fields as $field) {
            $workflowData = [
                'parentUuid' => $parentUuid,
                'column' => $field,
                'textAiModel' => $model,
                'customPrompt' => trim((string) ($params['prompt'] ?? '')),
            ];

            $result = $this->workflowProcessingService->processFilelistFilesForMetadataGeneration(
                $workflowData,
                $workflowDataFiles,
                $languageParts,
                'fileMetadata',
                $this->sendRequestService,
            );

            $remainingPayload = $result['payload'] ?? [];
            $remainingBulkPayload = $result['bulkPayload'] ?? [];

            if (!empty($remainingPayload)) {
                $serverResult = $this->sendRequestService->sendDataRequest(
                    'createMassAction',
                    [
                        'uuid' => $parentUuid,
                        'payload' => $remainingPayload,
                        'scope' => 'fileMetadata',
                        'type' => 'metadata',
                    ],
                    '',
                    strtoupper($langIsoCode),
                    ['text' => $model],
                );

                if ('Error' === $serverResult->getType()) {
                    return new CallToolResult(
                        [new TextContent('Server error: '.($serverResult->getResponseData()['message'] ?? 'unknown'))],
                        isError: true,
                    );
                }

                $this->backgroundTaskRepository->insertBackgroundTasks($remainingBulkPayload);
            }

            $allFailedFiles = array_merge($allFailedFiles, $result['failedFilesMetadata'] ?? []);
        }

        $failedFiles = array_unique($allFailedFiles);
        $allSkipped = array_merge($skipped, $failedFiles);
        $totalFiles = count($fileUids) - count($allSkipped);

        $text = sprintf("## Batch file metadata generation started\n\n");
        $text .= sprintf("**Task ID:** `%s`\n", $parentUuid);
        $text .= sprintf("**Files:** %d | **Model:** %s\n", $totalFiles, $model);

        if (!empty($allSkipped)) {
            $text .= sprintf("\n⚠️ Skipped files: %s (not found or not accessible)\n", implode(', ', $allSkipped));
        }

        $text .= sprintf(
            "\nProcessing happens in the background, and nothing is written yet. When the "
            .'user wants the result now, check **readTaskStatus(taskId: "%s")** once; when it reports finished, read the suggestions with '
            .'**readTaskResults(taskId: "%s")** and persist the ones you keep with **writeRecords**.',
            $parentUuid,
            $parentUuid,
        );

        return $this->textResult($text);
    }
}
