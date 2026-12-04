<?php

namespace App\Services\Widgets;

/**
 * The version of the rules a widget's TSX is validated against
 * (resources/js/widgets/validator) and of the runtime hardening that backs
 * them (resources/js/widgets/runtime/harden-intrinsics.ts). Every widget
 * stores the version it was last checked under; one stored under an older
 * version is checked again before its module is served again
 * ({@see WidgetDefinitionService::recheck()}, `widgets:revalidate`).
 *
 * WidgetRulesVersionTest pins a hash of those files, of the files the
 * validator reads from outside its folder and of the typescript and
 * lucide-react versions in bun.lock: changing any of them fails it until
 * VERSION is bumped and the hash updated, so the rules never change without
 * the stored widgets being re-checked.
 */
final class WidgetRules
{
    /**
     * 1: the rules widgets were first saved under. 2: fork hardening.
     * 3: wm.open, RegExp, state, interactive primitives, lazy data.
     * 4: chart keys and ids are plain names; chart colors follow the paint
     * grammar; rows keep only paint and data names of element attributes.
     * 5: origin is a data name a row keeps.
     * 6: the JS dependency updates of the sync to upstream #1500 (the rule
     * sources reformatted; the icon names of the newer lucide are accepted as
     * well, none removed: lucide names are looked up through the app's icon
     * module, which keeps the icons lucide 1.0 removed).
     * 7: only what is purely a type is skipped; function declarations sit at
     * the top or in a block; an element is used, never inspected, and the
     * components widgets get are sealed. The rules now also cover the files
     * the validator reads and the typescript and lucide-react versions.
     */
    public const int VERSION = 7;

    /**
     * What a widget that no longer passes the rules is served instead of its
     * module: a component that draws nothing, in the shape the compiler emits,
     * so every loader takes it and nothing can serve the old code by mistake.
     */
    public const string InertModule = 'function BlockedWidget(){return null}export{BlockedWidget as default};';

    /** The `phase` of the last_error a widget blocked by the rules carries. */
    public const string ErrorPhase = 'rules';
}
