<?php

declare(strict_types=1);

namespace App\Services\Messages;

use App\Models\CallSessionState;
use App\Models\IntakeFlowStep;
use App\Services\Flows\PostCallActions;
use App\Services\Flows\TemplateEvaluator;
use Illuminate\Support\Str;

/**
 * Writes the summary saved on an AI-taken message.
 *
 * If the call's orchestration has a Save Summary step, its template is
 * filled in with what the caller said ({{ caller_name }}, …). If not,
 * every captured field goes on its own "Label: value" line, so nothing
 * the caller gave is dropped from the message.
 */
class MessageSummaryBuilder
{
    public const STEP_KEY = 'save_summary';

    /** Fields listed first in the default layout, in this order. */
    private const LEADING_FIELDS = ['caller_name', 'caller_phone', 'reason'];

    public function __construct(
        private readonly TemplateEvaluator $templates,
    ) {}

    public function build(CallSessionState $state): ?string
    {
        $actions = app(PostCallActions::class);
        $context = $actions->contextFor($state);

        $step = $this->summaryStep($state, $context, $actions);
        $template = $step ? trim((string) ($step->step_params['summary_template'] ?? '')) : '';

        $summary = $template !== ''
            ? $this->render($template, $context)
            : $this->defaultSummary($context['slots'] ?? []);

        return $summary === '' ? null : $summary;
    }

    /**
     * @param  array<string, mixed>  $context
     */
    public function render(string $template, array $context): string
    {
        return trim($this->templates->render($template, $context));
    }

    /**
     * One "Label: value" line per non-empty field.
     *
     * @param  array<string, mixed>  $fields
     */
    public function defaultSummary(array $fields): string
    {
        $ordered = array_merge(
            array_intersect_key(array_flip(self::LEADING_FIELDS), $fields),
            $fields,
        );

        // The writer adds canonical caller_name/phone/reason next to
        // whatever the model called them (name, phone, details, …).
        // Show each value once.
        $seen = [];
        $lines = [];
        foreach ($ordered as $key => $value) {
            $text = $this->stringify($value);
            if ($text === '' || isset($seen[$text])) {
                continue;
            }
            $seen[$text] = true;
            $lines[] = self::label((string) $key).': '.$text;
        }

        return implode("\n", $lines);
    }

    public static function label(string $key): string
    {
        return Str::of($key)->replace(['_', '-', '.'], ' ')->squish()->ucfirst()->toString();
    }

    /**
     * The last Save Summary step the call reached.
     *
     * @param  array<string, mixed>  $context
     */
    private function summaryStep(CallSessionState $state, array $context, PostCallActions $actions): ?IntakeFlowStep
    {
        $steps = array_filter(
            $actions->actionsFor($state, $context),
            fn (IntakeFlowStep $s) => $s->intakeGoal?->key === self::STEP_KEY,
        );

        return $steps === [] ? null : end($steps);
    }

    private function stringify(mixed $value): string
    {
        if (is_bool($value)) {
            return $value ? 'Yes' : 'No';
        }
        if (is_array($value)) {
            return implode(', ', array_filter(array_map(fn ($v) => $this->stringify($v), $value), fn ($v) => $v !== ''));
        }

        return trim((string) $value);
    }
}
