<?php

use App\Models\User;

use function Pest\Laravel\actingAs;

/**
 * The phone's bar reads the sidebar's own words (upstream #1464), never a
 * shorter swap, and the fork's bar has five tabs: Dashboard, Cashflow,
 * Transactions, Budgets and More. So the full labels have to fit at 360px,
 * the narrowest common phone, in every language the app speaks. The bar is
 * `justify-evenly`: tabs that do not fit can spill past either of its edges,
 * and `scrollWidth` misses the left one, so every box is measured instead.
 * A failure lists which label is too wide and by how many pixels.
 */
it('fits the five full labels of the bar at 360px', function (string $locale, array $labels) {
    $user = User::factory()->onboarded()->create(['locale' => $locale, 'currency_code' => 'EUR']);

    actingAs($user);

    $page = visit('/budgets')->resize(360, 740);

    $bar = json_decode($page->script(<<<'JS'
        (async () => {
            const pause = (ms) => new Promise((resolve) => setTimeout(resolve, ms));
            const tabsOf = (nav) => [
                ...nav.querySelectorAll(':scope > a, :scope > [data-test="mobile-nav-more"]'),
            ];
            const deadline = Date.now() + 10000;
            let nav = document.querySelector('[data-test="mobile-nav"]');
            while ((!nav || tabsOf(nav).length < 5 || nav.getBoundingClientRect().width === 0) && Date.now() < deadline) {
                await pause(50);
                nav = document.querySelector('[data-test="mobile-nav"]');
            }
            if (!nav) {
                return JSON.stringify({ labels: [], problems: ['no [data-test="mobile-nav"] on the page'] });
            }

            await document.fonts.ready;
            // Reading a box forces layout; the pause lets a late render land.
            await pause(100);

            const tolerance = 0.5;
            const round = (value) => Math.round(value * 100) / 100;
            const px = (style, property) => parseFloat(style.getPropertyValue(property)) || 0;
            const problems = [];

            const navBox = nav.getBoundingClientRect();
            const navStyle = getComputedStyle(nav);
            const content = {
                left: navBox.left + px(navStyle, 'border-left-width') + px(navStyle, 'padding-left'),
                right: navBox.right - px(navStyle, 'border-right-width') - px(navStyle, 'padding-right'),
            };

            if (navBox.left < -tolerance || navBox.right > window.innerWidth + tolerance) {
                problems.push({ what: 'bar outside the viewport', left: round(navBox.left), right: round(navBox.right), viewport: window.innerWidth });
            }
            if (document.documentElement.scrollWidth > window.innerWidth) {
                problems.push({ what: 'page scrolls sideways', scrollWidth: document.documentElement.scrollWidth, viewport: window.innerWidth });
            }

            const tabs = tabsOf(nav);
            const labels = tabs.map((tab) => tab.querySelector(':scope > span')?.textContent.trim() ?? null);

            tabs.forEach((tab, index) => {
                const label = labels[index];
                const box = tab.getBoundingClientRect();
                const style = getComputedStyle(tab);

                if (box.left < content.left - tolerance) {
                    problems.push({ what: "tab past the bar's left edge", label, by: round(content.left - box.left) });
                }
                if (box.right > content.right + tolerance) {
                    problems.push({ what: "tab past the bar's right edge", label, by: round(box.right - content.right) });
                }

                const span = tab.querySelector(':scope > span');
                if (!span) {
                    problems.push({ what: 'tab without a label', index });
                } else {
                    const text = span.getBoundingClientRect();
                    const inner = {
                        left: box.left + px(style, 'padding-left'),
                        right: box.right - px(style, 'padding-right'),
                    };
                    if (text.left < inner.left - tolerance || text.right > inner.right + tolerance) {
                        problems.push({
                            what: 'label wider than its tab',
                            label,
                            labelWidth: round(text.width),
                            room: round(inner.right - inner.left),
                            by: round(Math.max(inner.left - text.left, text.right - inner.right)),
                        });
                    }
                }

                if (index > 0) {
                    const previous = tabs[index - 1].getBoundingClientRect();
                    if (box.left < previous.right - tolerance) {
                        problems.push({ what: 'tabs overlap', label, previous: labels[index - 1], by: round(previous.right - box.left) });
                    }
                }
            });

            return JSON.stringify({ labels, problems });
        })()
    JS), true);

    expect($bar['labels'])->toBe($labels)
        ->and($bar['problems'])->toBe([]);

    $page->assertNoJavascriptErrors();
})->with([
    'English' => ['en', ['Dashboard', 'Cashflow', 'Transactions', 'Budgets', 'More']],
    'Spanish' => ['es', ['Panel', 'Flujo de Caja', 'Movimientos', 'Presupuestos', 'Más']],
    'French' => ['fr', ['Tableau', 'Trésorerie', 'Transactions', 'Budgets', 'Plus']],
]);
