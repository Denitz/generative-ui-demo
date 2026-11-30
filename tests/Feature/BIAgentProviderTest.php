<?php

namespace Tests\Feature;

use App\Neuron\BIAgent;
use InvalidArgumentException;
use NeuronAI\Providers\Anthropic\Anthropic;
use NeuronAI\Providers\OpenAI\OpenAI;
use NeuronAI\Providers\ZAI\ZAI;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class BIAgentProviderTest extends TestCase
{
    /**
     * @param  class-string  $expectedProvider
     */
    #[TestWith(['anthropic', Anthropic::class])]
    #[TestWith(['openai', OpenAI::class])]
    #[TestWith(['zai', ZAI::class])]
    public function test_the_llm_is_selected_by_the_configured_provider(string $provider, string $expectedProvider): void
    {
        config([
            'services.ai.provider' => $provider,
            "services.{$provider}.key" => 'test-key',
        ]);

        $this->assertInstanceOf($expectedProvider, BIAgent::make()->getProvider());
    }

    public function test_an_unknown_provider_is_refused(): void
    {
        config(['services.ai.provider' => 'unknown']);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Unsupported AI provider [unknown]. Use "anthropic", "openai" or "zai".');

        BIAgent::make()->getProvider();
    }
}
