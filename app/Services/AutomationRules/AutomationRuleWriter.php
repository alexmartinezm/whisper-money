<?php

namespace App\Services\AutomationRules;

use App\Enums\RuleOrigin;
use App\Models\AutomationRule;
use App\Models\Space;
use App\Models\User;
use App\Services\Concerns\DerivesUpdateRules;
use App\Services\Labels\ArchivedLabelGuard;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Creating and editing an automation rule, shared by the rule MCP tools and
 * `/api/v1/automation-rules`, with the rules both validate the plain fields
 * with. The conditions arrive checked against RuleConditions and the category
 * and labels already found in the space, each caller naming the valid ids its
 * own way. A rule always keeps at least one action, a category or labels;
 * leaving it without one is a ValidationException under `action_category_id`.
 *
 * Every write touches the rule: its `updated_at` keys the match cache of
 * AutomationRuleApplier, so a preview never outlives the rule it was made for.
 */
class AutomationRuleWriter
{
    use DerivesUpdateRules;

    /**
     * The largest value the `priority` column holds.
     */
    private const int MaxPriority = 2_147_483_647;

    /**
     * The longest note a rule appends, the same as a transaction's own notes.
     */
    private const int MaxNoteLength = 10_000;

    /**
     * The most labels one rule applies.
     */
    public const int MaxLabels = 50;

    /**
     * @return array<string, array<mixed>>
     */
    public static function createRules(): array
    {
        return [
            'title' => ['required', 'string', 'max:'.AutomationRule::MAX_TITLE_LENGTH],
            'priority' => ['required', 'integer', 'min:0', 'max:'.self::MaxPriority],
            'action_note' => ['sometimes', 'nullable', 'string', 'max:'.self::MaxNoteLength],
            'action_label_ids' => ['sometimes', 'array', 'max:'.self::MaxLabels],
        ];
    }

    /**
     * Every field is optional: only what is sent changes.
     *
     * @return array<string, array<mixed>>
     */
    public static function updateRules(): array
    {
        return self::everyFieldOptional(self::createRules());
    }

    /**
     * @param  array{title: string, priority: int, rules_json: array<string, mixed>, action_category_id?: ?string, action_note?: ?string}  $attributes
     * @param  list<string>  $labelIds
     */
    public function create(User $user, Space $space, array $attributes, array $labelIds): AutomationRule
    {
        ArchivedLabelGuard::ensureAssignable($labelIds, attribute: 'action_label_ids');

        if (($attributes['action_category_id'] ?? null) === null && $labelIds === []) {
            throw ValidationException::withMessages([
                'action_category_id' => 'At least one action is required: pass action_category_id and/or action_label_ids.',
            ]);
        }

        // Together: a rule that lost its labels on the way would run with less
        // than it was asked to do.
        return DB::transaction(function () use ($user, $space, $attributes, $labelIds): AutomationRule {
            $rule = new AutomationRule([
                ...$attributes,
                'user_id' => $user->id,
                'space_id' => $space->id,
                'origin' => RuleOrigin::User->value,
            ]);
            $rule->save();

            if ($labelIds !== []) {
                $rule->labels()->sync($labelIds);
                $rule->touch();
            }

            return $rule;
        });
    }

    /**
     * Change only the fields in $changes.
     *
     * @param  array<string, mixed>  $changes  any of `title`, `priority`, `rules_json`, `action_category_id` and `action_note`
     * @param  list<string>|null  $labelIds  the replacement labels, or null to keep the current ones
     */
    public function update(AutomationRule $rule, array $changes, ?array $labelIds): AutomationRule
    {
        ArchivedLabelGuard::ensureAssignable($labelIds ?? [], $rule->labelIds(), 'action_label_ids');

        $rule->fill($changes);

        // A new note is plain text, whatever the old one was encrypted with.
        if (array_key_exists('action_note', $changes)) {
            $rule->action_note_iv = null;
        }

        // The rule must keep at least one action. Compare against the labels it
        // would have after this edit (the new set if provided, else current).
        $labelCount = $labelIds !== null ? count($labelIds) : $rule->labels()->count();

        if ($rule->action_category_id === null && $labelCount === 0) {
            throw ValidationException::withMessages([
                'action_category_id' => 'An automation rule must keep at least one action: a category or labels.',
            ]);
        }

        $rule->save();

        if ($labelIds !== null) {
            $rule->labels()->sync($labelIds);
        }

        $rule->touch();

        return $rule->refresh();
    }
}
