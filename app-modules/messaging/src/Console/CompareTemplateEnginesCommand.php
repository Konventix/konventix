<?php

declare(strict_types=1);

namespace Konventix\Messaging\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Blade;
use Konventix\Messaging\Models\TemplateOverride;
use Konventix\Messaging\Templates\TemplateInterpreter;
use Konventix\Messaging\Templates\TemplateOverrideGuard;
use Konventix\Messaging\Templates\TemplateRegistry;
use Konventix\Platform\Locales\Locales;
use Throwable;

/**
 * Read-only proof for switching `messaging.templates.engine` to
 * `interpreter` (#745): renders every stored override, subject and body,
 * through today's guarded Blade and through the interpreter against its
 * template's sample payload and lists each one whose result differs. It
 * writes nothing and sends nothing. Exit code 1 when anything differs, so
 * the operator can run it on staging and production before flipping the
 * switch.
 */
final class CompareTemplateEnginesCommand extends Command
{
    protected $signature = 'messaging:compare-template-engines';

    protected $description = 'Compare how every stored template override renders under Blade and under the interpreter (Messaging, read-only).';

    public function handle(TemplateRegistry $registry, TemplateOverrideGuard $guard, TemplateInterpreter $interpreter): int
    {
        $checked = 0;
        $differences = 0;

        foreach (TemplateOverride::withoutBrandScope()->orderBy('id')->cursor() as $override) {
            if (! $registry->has($override->template_key)) {
                continue;
            }

            $sample = $registry->get($override->template_key)->sample;

            foreach (['subject' => $override->subject, 'body' => $override->body] as $field => $text) {
                if ($text === null) {
                    continue;
                }

                $checked++;
                $verdict = $this->compare($guard, $interpreter, $text, $override->locale, $sample);

                if ($verdict !== null) {
                    $differences++;
                    $this->line(sprintf('%s %s (%s, brand %s): %s', $override->template_key, $field, $override->locale, $override->brand_id, $verdict));
                }
            }
        }

        $this->info(sprintf('%d override text(s) checked, %d differ.', $checked, $differences));

        return $differences === 0 ? self::SUCCESS : self::FAILURE;
    }

    /**
     * @param  array<string, mixed>  $sample
     * @return string|null what differs, or null when both engines agree
     */
    private function compare(TemplateOverrideGuard $guard, TemplateInterpreter $interpreter, string $text, string $locale, array $sample): ?string
    {
        return app(Locales::class)->within($locale, function () use ($guard, $interpreter, $text, $sample): ?string {
            // Blade as it runs today: the guard first, and a refused text is not rendered.
            $engine = config(TemplateInterpreter::CONFIG_KEY);
            config([TemplateInterpreter::CONFIG_KEY => 'blade']);

            try {
                $guard->assertSafe($text);
                $blade = Blade::render($text, $sample);
            } catch (Throwable) {
                $blade = null;
            } finally {
                config([TemplateInterpreter::CONFIG_KEY => $engine]);
            }

            try {
                $interpreted = $interpreter->render($text, $sample);
            } catch (Throwable) {
                $interpreted = null;
            }

            return match (true) {
                $blade === $interpreted => null,
                $blade === null => 'only the interpreter renders it',
                $interpreted === null => 'the interpreter refuses or fails on it, Blade renders it',
                default => 'the output differs',
            };
        });
    }
}
