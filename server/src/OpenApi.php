<?php
declare(strict_types=1);

namespace TaskMan;

/** OpenAPI 3.1 spec generated from the tool registry (ChatGPT GPT Actions, Gemini function calling, scripts). */
final class OpenApi
{
    /** GPT Actions allow at most 30 operations; these are left out of the "gpt" profile. */
    private const GPT_SKIP = ['file_history', 'restore_file', 'delete_file', 'set_model_catalog', 'report_model', 'save_user',
        'set_project_access', 'list_users', 'get_settings', 'save_settings', 'bot_link_code', 'bot_unlink', 'bot_setup',
        'send_daily_digest_now', 'mail_test', 'mail_check_now', 'reindex_file_text', 'approve_reply_draft', 'ask_project_ai'];

    public static function spec(string $baseUrl, string $profile = 'full'): array
    {
        $paths = [];
        foreach (Tools::all() as $name => $t) {
            if ($profile === 'gpt' && in_array($name, self::GPT_SKIP, true)) {
                continue;
            }
            $desc = $t['description'];
            if ($profile === 'gpt' && mb_strlen($desc) > 300) {
                $desc = mb_substr($desc, 0, 297) . '...';
            }
            $paths["/api/tools/$name"] = ['post' => [
                'operationId' => $name,
                'summary' => mb_substr($t['description'], 0, 80),
                'description' => $desc,
                'x-openai-isConsequential' => !$t['read'],
                'requestBody' => ['required' => true, 'content' => ['application/json' => ['schema' => $t['input']]]],
                'responses' => [
                    '200' => ['description' => 'Result', 'content' => ['application/json' => ['schema' => ['type' => 'object']]]],
                    '4XX' => ['description' => 'Error', 'content' => ['application/json' => ['schema' => [
                        'type' => 'object', 'properties' => ['error' => ['type' => 'string']]]]]],
                ],
            ]];
        }
        return [
            'openapi' => '3.1.0',
            'info' => [
                'title' => 'TaskMAN API',
                'version' => '1.0.0',
                'description' => "Project hub shared by the user and AIs. Agent guide:\n\n" . Guide::text(),
            ],
            'servers' => [['url' => $baseUrl]],
            'components' => ['securitySchemes' => ['bearer' => ['type' => 'http', 'scheme' => 'bearer']]],
            'security' => [['bearer' => []]],
            'paths' => $paths,
        ];
    }
}
