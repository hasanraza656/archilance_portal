<?php

namespace App\Services\Mcp;

/**
 * What a tool returns when its answer is more than JSON: the data (shown as text) plus pictures.
 * Each image is ['label' => string, 'data' => base64 bytes, 'mime' => 'image/jpeg'].
 */
final class ToolResult
{
    /** @param array<int,array{label:string,data:string,mime:string}> $images */
    public function __construct(public mixed $data, public array $images = [])
    {
    }
}
