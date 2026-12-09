<?php

declare(strict_types=1);

namespace AutoDudes\AiSuiteMcp\Mcp\Tool\Generate;

use AutoDudes\AiSuite\Enumeration\GenerationLibraryEnumeration;
use AutoDudes\AiSuite\Service\GlobalInstructionService;
use AutoDudes\AiSuite\Service\LibraryService;
use AutoDudes\AiSuite\Service\MetadataService;
use AutoDudes\AiSuite\Service\UuidService;
use AutoDudes\AiSuiteMcp\Mcp\Tool\AbstractAiTool;
use AutoDudes\AiSuiteMcp\Mcp\Tool\ToolContext;
use AutoDudes\AiSuiteMcp\Mcp\Utility\DescriptionSnippets;
use Mcp\Types\CallToolResult;
use Mcp\Types\TextContent;

class GenerateFileMetadataTool extends AbstractAiTool
{
    protected ?string $requiredScope = 'mcp:generate';

    public function __construct(
        ToolContext $mcpToolContext,
        private readonly GlobalInstructionService $globalInstructionService,
        private readonly LibraryService $libraryService,
        private readonly MetadataService $metadataService,
        private readonly UuidService $uuidService,
    ) {
        parent::__construct($mcpToolContext);
    }

    public function getName(): string
    {
        return 'generateFileMetadata';
    }

    public function getDescription(): string
    {
        return 'Generate alt text, title and description for a file by looking at the file itself with AI vision '
            .DescriptionSnippets::COSTS_CREDITS.'. '
            .'The write target is sys_file_metadata, not sys_file.';
    }

    public function getSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'fileUid' => ['type' => 'integer', 'description' => 'sys_file UID. To save results, write to sys_file_metadata (not sys_file) — use readRecords(table: "sys_file_metadata", filters: {"file": fileUid}) to find the matching metadata UID.'],
                'model' => ['type' => 'string', 'description' => 'Vision model identifier. Omit to get a list of available models first.'],
                'fields' => [
                    'type' => 'array',
                    'items' => ['type' => 'string', 'enum' => ['alternative', 'title', 'description']],
                    'default' => ['alternative', 'title'],
                    'description' => 'Metadata fields to generate: alternative (alt text), title, description.',
                ],
                'language' => ['type' => 'string', 'description' => 'ISO language code (e.g. de, en). Defaults to the site default language.'],
                'prompt' => ['type' => 'string', 'description' => 'Own instruction for the generation. Replaces the predefined instruction of the field, so it has to state the wanted length and style itself. Omit to keep the predefined one.'],
            ],
            'required' => ['fileUid'],
        ];
    }

    protected function doExecute(array $params): CallToolResult
    {
        $fileUid = (int) $params['fileUid'];
        $model = (string) ($params['model'] ?? '');

        if ('' === $model) {
            return $this->listModels();
        }

        $fields = $params['fields'] ?? ['alternative', 'title'];
        $langIsoCode = $this->resolveLanguageIsoCode((string) ($params['language'] ?? ''), $this->referencePageId(0));

        $this->permissionService->validateModelAccess($model);
        $this->recordAccess->assertFileReadAccess($fileUid);

        try {
            $fileContent = $this->metadataService->getFileContent($fileUid);
            $filename = $this->metadataService->getFilename($fileUid);
        } catch (\Throwable $e) {
            $this->logger->error('GenerateFileMetadata: could not fetch file content, aborting metadata generation', [
                'fileUid' => $fileUid,
                'error' => $e->getMessage(),
            ]);

            return new CallToolResult(
                [new TextContent('Could not fetch file content: '.$e->getMessage())],
                isError: true,
            );
        }

        $folder = $this->fileFolderIdentifier($fileUid);
        $globalInstructions = null === $folder ? '' : $this->globalInstructionService->buildGlobalInstruction('files', 'metadata', null, $folder);
        $globalInstructionsOverride = null !== $folder && $this->globalInstructionService->checkOverridePredefinedPrompt('files', 'metadata', [$folder]);

        $text = $this->appendDataFlowInfo('', $model);
        $allSuggestions = [];
        $lastResult = [];

        foreach ($fields as $fieldLabel) {
            $uuid = $this->uuidService->generateUuid();

            $requestData = [
                'uuid' => $uuid,
                'field_label' => $fieldLabel,
                'request_content' => $fileContent,
                'global_instructions' => $globalInstructions,
                'override_predefined_prompt' => $globalInstructionsOverride,
                'custom_prompt' => trim((string) ($params['prompt'] ?? '')),
                'filename' => $filename,
            ];

            $result = $this->sendAiRequest('createMetadata', $requestData, ['text' => $model], $langIsoCode);
            $lastResult = $result;

            $metadataResult = $result['metadataResult'] ?? [];
            if (!empty($metadataResult)) {
                $allSuggestions[$fieldLabel] = $metadataResult;
            }
        }

        $text .= sprintf(
            "Generated suggestions for %d field(s):\n%s",
            count($allSuggestions),
            json_encode($allSuggestions, JSON_PRETTY_PRINT),
        );

        return $this->appendCreditInfo($this->textResult($text), $lastResult);
    }

    private function listModels(): CallToolResult
    {
        $librariesAnswer = $this->sendRequestService->sendLibrariesRequest(
            GenerationLibraryEnumeration::METADATA,
            'createMetadata',
            ['text'],
        );

        if ('Error' === $librariesAnswer->getType()) {
            return new CallToolResult(
                [new TextContent('Could not fetch available models. The AI Suite Server may be temporarily unavailable.')],
                isError: true,
            );
        }

        $libraries = $librariesAnswer->getResponseData()['textGenerationLibraries'] ?? [];
        $filtered = $this->libraryService->prepareLibraries(
            array_filter($libraries, static fn ($lib): bool => is_array($lib) && LibraryService::isVisionLibrary($lib)),
        );

        if (empty($filtered)) {
            return new CallToolResult(
                [new TextContent($this->translateOrFallback(
                    'hint.no_vision_model',
                    [],
                    'No vision model is available: file metadata needs a model that can see the image. Ask an administrator to grant a vision model to your backend group, or describe the image yourself and write the metadata with writeRecords.',
                ))],
            );
        }

        $text = "Available models:\n\n";
        $i = 1;
        foreach ($filtered as $library) {
            $text .= $this->modelListLine($i, $library);
            ++$i;
        }
        $text .= "\nEach generation costs at least one credit.";
        $text .= "\nCall this tool again with the first model unless the request named one; say which you picked.";

        return $this->textResult($text);
    }
}
