<?php

declare(strict_types=1);

namespace AutoDudes\AiSuiteMcp\Mcp\Tool\Image;

use AutoDudes\AiSuite\Enumeration\GenerationLibraryEnumeration;
use AutoDudes\AiSuite\Service\AiImageStoreService;
use AutoDudes\AiSuite\Service\GlobalInstructionService;
use AutoDudes\AiSuite\Service\LibraryService;
use AutoDudes\AiSuite\Service\UuidService;
use AutoDudes\AiSuiteMcp\Mcp\Service\FilePreviewService;
use AutoDudes\AiSuiteMcp\Mcp\Tool\AbstractAiTool;
use AutoDudes\AiSuiteMcp\Mcp\Tool\ToolContext;
use Mcp\Types\CallToolResult;
use Mcp\Types\Content;
use Mcp\Types\TextContent;
use TYPO3\CMS\Core\Resource\File;
use TYPO3\CMS\Core\Resource\Folder;
use TYPO3\CMS\Core\Type\Bitmask\Permission;

class GenerateImageTool extends AbstractAiTool
{
    protected ?string $requiredScope = 'mcp:image';
    // FAL writes bypass versioningWS, so no write mode undoes this.
    protected bool $destructiveHint = true;

    public function __construct(
        ToolContext $mcpToolContext,
        private readonly GlobalInstructionService $globalInstructionService,
        private readonly LibraryService $libraryService,
        private readonly UuidService $uuidService,
        private readonly AiImageStoreService $aiImageStore,
        private readonly FilePreviewService $filePreviewService,
    ) {
        parent::__construct($mcpToolContext);
    }

    public function getName(): string
    {
        return 'generateImage';
    }

    public function getDescription(): string
    {
        return 'Create a brand-new image from a text description (costs credits). '
            .'Use it whenever the user asks to generate, create, draw or paint an image, picture, photo or illustration. '
            .'Writes straight to FAL and returns the new file UID with a preview; to import an existing image use uploadMedia.';
    }

    public function getSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'prompt' => ['type' => 'string', 'description' => 'Image description/prompt'],
                'model' => ['type' => 'string', 'description' => 'Image model identifier. Omit to get a list of available models first.'],
                'size' => [
                    'type' => 'string',
                    'enum' => ['256x256', '512x512', '1024x1024', '1024x1792', '1792x1024'],
                    'default' => '1024x1024',
                ],
                'targetFolder' => ['type' => 'string', 'default' => '1:/user_upload/', 'description' => 'FAL folder for the generated image'],
                'pageId' => ['type' => 'integer', 'description' => 'Page context for global instructions (optional)'],
                'language' => ['type' => 'string', 'description' => 'ISO language code (e.g. de, en). Defaults to the site default language.'],
            ],
            'required' => ['prompt'],
        ];
    }

    protected function doExecute(array $params): CallToolResult
    {
        $model = (string) ($params['model'] ?? '');

        if ('' === $model) {
            return $this->listModels((int) ($params['pageId'] ?? 0));
        }

        $this->permissionService->validateModelAccess($model);

        $pageId = (int) ($params['pageId'] ?? 0);
        $langIsoCode = $this->resolveLanguageIsoCode((string) ($params['language'] ?? ''), $pageId > 0 ? $pageId : 1);

        if ($pageId > 0) {
            $this->recordAccess->assertPagePerm($pageId, Permission::PAGE_SHOW);
            if ($this->isPageExcludedFromAi($pageId)) {
                return new CallToolResult(
                    [new TextContent($this->translateOrFallback('hint.page_excluded_from_ai', [$pageId], "Page {$pageId} excluded from AI processing."))],
                    isError: true,
                );
            }
        }

        $uuid = $this->uuidService->generateUuid();
        $targetFolder = $this->normalizeTargetFolder((string) ($params['targetFolder'] ?? '1:/user_upload/'));
        $prompt = (string) ($params['prompt'] ?? '');

        $this->recordAccess->assertFolderWriteAccess($targetFolder);

        if ($pageId > 0) {
            $globalInstructions = $this->globalInstructionService->buildGlobalInstruction('pages', 'imageWizard', $pageId);
        } else {
            $globalInstructions = $this->globalInstructionService->buildGlobalInstruction('files', 'imageWizard', null, $targetFolder);
        }

        $result = $this->sendAiRequest('createImage', [
            'uuid' => $uuid,
            'progress' => 'prepare',
            'global_instructions' => $globalInstructions,
            'size' => $params['size'] ?? '1024x1024',
            'targetFolder' => $targetFolder,
        ], ['image' => $model], $langIsoCode, $prompt, $pageId);

        $images = $result['images'] ?? [];
        $imageTitles = $result['imageTitles'] ?? [];
        if (!is_array($images) || [] === $images) {
            return $this->appendCreditInfo(
                new CallToolResult(
                    [new TextContent($this->appendDataFlowInfo('Image generation failed: AI model returned no images.', $model))],
                    isError: true,
                ),
                $result,
            );
        }

        if ('Midjourney' === $model) {
            return $this->appendCreditInfo(
                new CallToolResult(
                    [new TextContent('Midjourney requires an interactive selection step that is not yet supported via MCP. Please use the TYPO3 backend to generate Midjourney images, or choose Flux/GPTImage here.')],
                    isError: true,
                ),
                $result,
            );
        }

        $first = $images[0];
        $imageUrl = (string) (is_array($first) ? ($first['url'] ?? '') : $first);
        if ('' === $imageUrl) {
            return $this->appendCreditInfo(
                new CallToolResult(
                    [new TextContent($this->appendDataFlowInfo('Image generation failed: response contained no image URL.', $model))],
                    isError: true,
                ),
                $result,
            );
        }
        $imageTitle = (string) ($imageTitles[0] ?? '');

        try {
            $newFile = $this->storeImageInFolder($imageUrl, $imageTitle, $targetFolder, $model);
        } catch (\Throwable $e) {
            $this->logger->error('Failed to persist generated image to FAL', [
                'imageUrl' => $imageUrl,
                'targetFolder' => $targetFolder,
                'error' => $e->getMessage(),
            ]);

            return $this->appendCreditInfo(
                new CallToolResult(
                    [new TextContent($this->appendDataFlowInfo('Image was generated but could not be saved to file storage: '.$e->getMessage(), $model))],
                    isError: true,
                ),
                $result,
            );
        }

        $text = $this->appendDataFlowInfo('', $model);
        $text .= sprintf('Image generated and saved. File UID: %d (stored in %s).', $newFile->getUid(), $targetFolder);

        /** @var list<Content> $content */
        $content = [new TextContent($text)];
        $preview = $this->filePreviewService->generate($newFile, 256, 256);
        if (null !== $preview) {
            $content[] = $preview;
        }

        return $this->appendCreditInfo(new CallToolResult($content, structuredContent: [
            'batch' => ['total' => 1, 'succeededUids' => [$newFile->getUid()], 'failedCount' => 0, 'skippedCount' => 0],
        ]), $result);
    }

    private function listModels(int $pageId): CallToolResult
    {
        if ($pageId > 0) {
            $this->recordAccess->assertPagePerm($pageId, Permission::PAGE_SHOW);
        }

        return $this->listAvailableModels(
            $this->libraryService,
            GenerationLibraryEnumeration::IMAGE,
            'createImage',
            ['image'],
            ['image' => 'Image generation models'],
            pageId: $pageId,
        );
    }

    private function storeImageInFolder(string $imageUrl, string $imageTitle, string $targetFolder, string $model): File
    {
        return $this->aiImageStore->store($imageUrl, $imageTitle, $this->resolveTargetFolder($targetFolder), $model);
    }

    private function resolveTargetFolder(string $targetFolder): Folder
    {
        return $this->resourceFactory->getFolderObjectFromCombinedIdentifier($targetFolder);
    }

    private function normalizeTargetFolder(string $targetFolder): string
    {
        $combined = $targetFolder;
        if (!preg_match('/^\d+:/', $combined)) {
            $combined = '1:'.$combined;
        }
        [$storagePrefix, $folderPath] = explode(':', $combined, 2);

        return $storagePrefix.':'.rtrim($folderPath, '/').'/';
    }
}
