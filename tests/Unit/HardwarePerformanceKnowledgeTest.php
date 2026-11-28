<?php

namespace Tests\Unit;

use App\Services\GeminiService;
use Tests\TestCase;

class HardwarePerformanceKnowledgeTest extends TestCase
{
    public function test_ai_prompt_contains_sourced_separate_suites_and_pairing_guardrails(): void
    {
        $service = new class extends GeminiService {
            public function prompt(): string { return $this->system(); }
        };
        $prompt = $service->prompt();
        $this->assertStringContainsString('2026-10-29', $prompt);
        $this->assertStringContainsString('Never multiply CPU scores', $prompt);
        $this->assertStringContainsString('ray_tracing_native_ultra_fps', $prompt);
        $this->assertStringContainsString('multi_thread_app_percent', $prompt);
        $data = json_decode(file_get_contents(app_path('Support/hardware-performance-knowledge.json')), true, 512, JSON_THROW_ON_ERROR);
        $this->assertCount(48, $data['gpu']);
        $this->assertCount(41, $data['cpu']);
        $this->assertSame([203.8, 167.3, 110.8], $data['gpu']['GeForce RTX 5090']['raster_native_ultra_fps']);
        foreach ($data['gpu'] as $suites) {
            foreach ($suites as $values) {
                $this->assertCount(3, $values);
                foreach ($values as $fps) {
                    $this->assertTrue($fps === null || (is_numeric($fps) && $fps >= 0));
                }
            }
        }
    }
}
