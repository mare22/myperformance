<?php

declare(strict_types=1);

namespace App\Domain\Ai\Tools;

use App\Domain\Ai\McpRun;
use App\Domain\Ai\Questions;
use App\Models\AiRunToken;

/**
 * Ask the athlete up to four questions as a form in the chat. A run cannot wait for a person, so
 * the form is stored with the answer being written and the run ends; what the athlete picks comes
 * back as their next message (Questions).
 */
final class AskAthleteTool extends McpTool
{
    protected string $name = 'ask_athlete';

    protected string $title = 'Ask the athlete';

    protected string $description = <<<'TXT'
        Ask the athlete 1 to 4 questions as a form with choices in the chat, instead of a list of questions in the text. Use it when their answer changes what you do next and their data does not hold it: how many days a week, where they can run on a weekday, a niggle, which of two goals. Never ask what a tool can tell you. Each question: header (one or two words), question (one sentence), options (2 to 6 likely answers from their own situation: label, and description when it helps), multi true when several can hold at once. The app adds "something else" with a text field and lets them skip, so never add such an option. Once per answer, and it is the LAST thing you do: after it write one short sentence at most and stop - the questions are on the screen, do not repeat them. Their choices arrive as their next message.
        TXT;

    public function scopes(): array
    {
        return [AiRunToken::SCOPE_CHAT];
    }

    public function writes(): bool
    {
        return true;
    }

    protected function properties(): array
    {
        return [
            'questions' => ['type' => 'array', 'minItems' => 1, 'maxItems' => 4, 'items' => ['type' => 'object', 'additionalProperties' => false, 'required' => ['header', 'question', 'options'], 'properties' => [
                'header' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 24],
                'question' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 240],
                'multi' => ['type' => 'boolean', 'description' => 'Several answers can be picked (default false).'],
                'options' => ['type' => 'array', 'minItems' => 2, 'maxItems' => 6, 'items' => ['type' => 'object', 'additionalProperties' => false, 'required' => ['label'], 'properties' => [
                    'label' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 80],
                    'description' => ['type' => 'string', 'maxLength' => 160],
                ]]],
            ]]],
        ];
    }

    protected function required(): array
    {
        return ['questions'];
    }

    protected function run(McpRun $run, array $args): array
    {
        $count = Questions::ask($run, $args['questions']);

        return ['asked' => $count, 'note' => 'The form is on the athlete\'s screen. End your answer now; what they choose is their next message.'];
    }
}
