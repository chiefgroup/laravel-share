<?php

return [
    'node' => [
        'host' => env('QF_SHARE_JSON_NODE_HOST', '127.0.0.1'),
        //jsonrpc
        'port' => env('QF_SHARE_JSON_NODE_PORT', 9503),
        //jsonrpc-http
        'port_http' => env('QF_SHARE_JSON_NODE_PORT_HTTP', 9504)
    ],
    // RPC 超时（秒）：timeout 为单次请求超时，connect_timeout 为连接超时；留空表示 Guzzle 默认（不限制）
    'timeout' => env('QF_SHARE_RPC_TIMEOUT'),
    'connect_timeout' => env('QF_SHARE_RPC_CONNECT_TIMEOUT'),
];