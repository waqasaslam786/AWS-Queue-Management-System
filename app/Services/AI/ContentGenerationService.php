<?php

namespace App\Services\AI;

use App\Models\Product;
use Illuminate\Support\Facades\Http;

/**
 * ContentGenerationService
 *
 * Generates product descriptions, SEO content using AI (Claude/OpenAI).
 *
 * Usage:
 *   $service = app(ContentGenerationService::class);
 *   $content = $service->generateProductDescription($product, 'professional', 'en');
 */
class ContentGenerationService
{
    public function generateProductDescription(
        Product $product,
        string  $tone = 'professional',
        string  $language = 'en',
    ): array {
        $productData = [
            'name'       => $product->name,
            'category'   => $product->category->name,
            'attributes' => $product->attributes->pluck('value', 'name'),
            'price'      => $product->price,
        ];

        $toneInstructions = match ($tone) {
            'casual'      => 'Write in a friendly, conversational tone.',
            'luxury'      => 'Write in an elevated, premium tone emphasizing exclusivity.',
            'technical'   => 'Focus on technical specifications and precise details.',
            default       => 'Write in a professional, informative tone.',
        };

        $prompt = <<<PROMPT
        Generate e-commerce content for this product. {$toneInstructions}
        Language: {$language}

        Product Data:
        {$this->formatProductData($productData)}

        Return ONLY a valid JSON object:
        {
          "content": "<full description 200-300 words>",
          "seo_title": "<SEO title under 60 chars>",
          "meta_description": "<meta description under 160 chars>",
          "keywords": ["keyword1", "keyword2", "keyword3"]
        }
        PROMPT;

        // Try Claude first, fall back to OpenAI
        $response = $this->callClaudeAPI($prompt)
            ?? $this->callOpenAIAPI($prompt);

        return json_decode($response, true) ?? [
            'content'          => 'Description unavailable.',
            'seo_title'        => $product->name,
            'meta_description' => $product->name,
            'keywords'         => [],
        ];
    }

    private function callClaudeAPI(string $prompt): ?string
    {
        $response = Http::withHeader('x-api-key', config('services.claude.key'))
            ->withHeader('anthropic-version', '2023-06-01')
            ->timeout(60)
            ->post('https://api.anthropic.com/v1/messages', [
                'model'      => 'claude-3-5-haiku-20241022',  // Fast + cheap for bulk
                'max_tokens' => 600,
                'messages'   => [
                    ['role' => 'user', 'content' => $prompt],
                ],
            ]);

        if ($response->successful()) {
            return $response->json('content.0.text');
        }

        return null;
    }

    private function callOpenAIAPI(string $prompt): ?string
    {
        $response = Http::withToken(config('services.openai.key'))
            ->timeout(60)
            ->post('https://api.openai.com/v1/chat/completions', [
                'model'    => 'gpt-4o-mini',  // Fast + cheap for bulk
                'messages' => [['role' => 'user', 'content' => $prompt]],
            ]);

        if ($response->successful()) {
            return $response->json('choices.0.message.content');
        }

        return null;
    }

    private function formatProductData(array $data): string
    {
        return collect($data)->map(fn($v, $k) =>
            is_array($v)
                ? "{$k}: " . collect($v)->map(fn($val, $key) => "{$key}: {$val}")->join(', ')
                : "{$k}: {$v}"
        )->join("\n");
    }
}
