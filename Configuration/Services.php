<?php

declare(strict_types=1);

use AutoDudes\AiSuite\Events\AfterButtonBarGeneratedEvent;
use AutoDudes\AiSuite\Events\CollectOnboardingStepsEvent;
use AutoDudes\AiSuiteMcp\Compat\ClassicModeBundle;
use AutoDudes\AiSuiteMcp\Controller\McpController;
use AutoDudes\AiSuiteMcp\EventListener\McpButtonBarEventListener;
use AutoDudes\AiSuiteMcp\Mcp\Command\McpCleanupCommand;
use AutoDudes\AiSuiteMcp\Mcp\Command\McpCreateTokenCommand;
use AutoDudes\AiSuiteMcp\Mcp\Command\McpServerCommand;
use AutoDudes\AiSuiteMcp\Mcp\Hooks\PasswordChangeHook;
use AutoDudes\AiSuiteMcp\Onboarding\McpOnboardingStep;
use Psr\Clock\ClockInterface;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

return function (ContainerConfigurator $configurator, ContainerBuilder $containerBuilder) {
    ClassicModeBundle::register(dirname(__DIR__));

    $services = $configurator->services();

    $services->defaults()
        ->private()
        ->autowire()
        ->autoconfigure()
    ;

    $services->load('AutoDudes\AiSuiteMcp\\', __DIR__.'/../Classes/')->exclude([
        __DIR__.'/../Classes/Domain/Model',
    ]);

    $services->set(McpController::class)
        ->public()
    ;

    $services->set(NativeClock::class);
    $services->alias(ClockInterface::class, NativeClock::class);

    $services->set(PasswordChangeHook::class)
        ->public()
    ;

    $services->set(McpCleanupCommand::class)
        ->tag('console.command', [
            'command' => 'ai-suite-mcp:cleanup',
            'description' => 'Clean up expired MCP OAuth tokens and sessions',
            'schedulable' => true,
        ])
    ;

    $services->set(McpCreateTokenCommand::class)
        ->tag('console.command', [
            'command' => 'ai-suite-mcp:create-token',
            'description' => 'Create an MCP access token for testing (e.g. MCP Inspector)',
            'schedulable' => false,
        ])
    ;

    $services->set(McpServerCommand::class)
        ->tag('console.command', [
            'command' => 'ai-suite-mcp:server',
            'description' => 'Run a local MCP server over stdio (trusted CLI clients only)',
            'schedulable' => false,
        ])
    ;

    $services->set(McpButtonBarEventListener::class)
        ->tag('event.listener', [
            'identifier' => 'ai-suite-mcp/button-bar',
            'event' => AfterButtonBarGeneratedEvent::class,
        ])
    ;

    $services->set(McpOnboardingStep::class)
        ->tag('event.listener', [
            'identifier' => 'ai-suite-mcp/onboarding',
            'event' => CollectOnboardingStepsEvent::class,
        ])
    ;
};
