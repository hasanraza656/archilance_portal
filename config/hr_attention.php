<?php

/**
 * HR "needs attention" page. The built-in summaries are written by the portal itself and need nothing here.
 * The optional AI helper (HR_AI_*) sends a short, anonymous facts sheet (no email, phone or full name) to YOUR OWN model
 * server and shows what it writes back. It is OFF until HR_AI_ENABLED=true and HR_AI_URL is set, and the page works
 * exactly the same without it.
 *
 * HR_AI_URL accepts any OpenAI-compatible server (vLLM, Ollama's /v1, llama.cpp server, LiteLLM ...): either the full
 * ".../v1/chat/completions" address or just the base ".../v1".
 */
return [
    'ai' => [
        'enabled' => filter_var(env('HR_AI_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
        'url'     => env('HR_AI_URL'),
        'key'     => env('HR_AI_KEY'),
        'model'   => env('HR_AI_MODEL', 'default'),
        'timeout' => (int) env('HR_AI_TIMEOUT', 25),
    ],
];
