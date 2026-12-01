<?php

return [
    'panel' => 'admin',
    'name' => 'CMF 助手',
    'driver' => env('CMF_AGENT_DRIVER', 'sync'),

    // 宿主准备好 Sanctum 后，可启用 Packstub 的 /mcp 端点。
    'enable_packstub_mcp' => false,
    'agent_access' => true,

    // 宿主定义的 CmfAgentTool 子类。写工具在聊天中需要人工批准。
    'tools' => [],
];
