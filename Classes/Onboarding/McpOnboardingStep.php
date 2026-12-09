<?php

declare(strict_types=1);

namespace AutoDudes\AiSuiteMcp\Onboarding;

use AutoDudes\AiSuite\Events\CollectOnboardingStepsEvent;
use AutoDudes\AiSuite\Onboarding\AbstractSettingsStep;
use AutoDudes\AiSuite\Onboarding\OnboardingNote;
use AutoDudes\AiSuite\Onboarding\OnboardingOption;
use AutoDudes\AiSuite\Onboarding\OnboardingQuestion;

class McpOnboardingStep extends AbstractSettingsStep
{
    private const LL = 'LLL:EXT:ai_suite_mcp/Resources/Private/Language/locallang_module.xlf:mcp.onboarding.';
    private const ENABLED = ['enableMcp' => '1'];

    public function __invoke(CollectOnboardingStepsEvent $event): void
    {
        $event->addStep($this);
    }

    public function getIdentifier(): string
    {
        return 'mcp';
    }

    public function getLabel(): string
    {
        return self::LL.'label';
    }

    public function getTitle(): string
    {
        return self::LL.'title';
    }

    public function getDescription(): string
    {
        return self::LL.'description';
    }

    public function getSorting(): int
    {
        return 50;
    }

    public function isRequired(): bool
    {
        return false;
    }

    public function isComplete(): bool
    {
        return '1' === $this->setting('enableMcp');
    }

    public function getQuestions(): array
    {
        return [
            new OnboardingQuestion('enableMcp', OnboardingQuestion::TYPE_TOGGLE, self::LL.'question.enable', self::LL.'question.enable.description'),
            new OnboardingQuestion('mcpWriteMode', OnboardingQuestion::TYPE_CHOICE, self::LL.'question.writeMode', '', [
                new OnboardingOption('workspace', self::LL.'option.workspace', self::LL.'option.workspace.description', true, 'actions-document-open'),
                new OnboardingOption('live', self::LL.'option.live', self::LL.'option.live.description', icon: 'actions-document-save'),
            ], visibleWhen: self::ENABLED),
            new OnboardingQuestion('mcpAllowRawHtmlWrite', OnboardingQuestion::TYPE_TOGGLE, self::LL.'question.rawHtml', self::LL.'question.rawHtml.description', advanced: true, visibleWhen: self::ENABLED),
        ];
    }

    public function getAnswers(): array
    {
        $answers = parent::getAnswers();
        if (!in_array($answers['mcpWriteMode'] ?? '', ['workspace', 'live'], true)) {
            $answers['mcpWriteMode'] = 'workspace';
        }

        return $answers;
    }

    public function getNotes(): array
    {
        return [new OnboardingNote(self::LL.'note.permission')];
    }

    public function getSummary(): array
    {
        if (!$this->isComplete()) {
            return [new OnboardingNote(self::LL.'summary.off')];
        }

        return [new OnboardingNote(self::LL.('live' === $this->setting('mcpWriteMode', 'workspace') ? 'summary.live' : 'summary.workspace'), OnboardingNote::SUCCESS)];
    }

    protected function getExtensionKey(): string
    {
        return 'ai_suite_mcp';
    }
}
