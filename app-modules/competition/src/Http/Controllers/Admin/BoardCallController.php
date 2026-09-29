<?php

declare(strict_types=1);

namespace Konventix\Competition\Http\Controllers\Admin;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Konventix\Competition\Actions\CallToPlay;
use Konventix\Competition\Enums\Permission;
use Konventix\Competition\Http\Controllers\Admin\Concerns\AnswersTheDesk;
use Konventix\Competition\Http\Controllers\Admin\Concerns\ScopesToOperator;
use Konventix\Competition\Models\Stage;

/** "Ask them to play" from the block modal (board design §7.4). `ManageSchedule`. */
final class BoardCallController
{
    use AnswersTheDesk;
    use ScopesToOperator;

    public function store(Request $request, string $stage, CallToPlay $call): RedirectResponse
    {
        Gate::authorize(Permission::ManageSchedule->value);

        /** @var Stage $model */
        $model = Stage::withoutBrandScope()->findOrFail($stage);
        $this->ensureOperatorOwns($model->brand_id);

        $roundKey = $request->validate(['roundKey' => ['nullable', 'string', 'regex:/^[a-z_]*\|\d+$/']])['roundKey'] ?? null;

        $addressed = $this->attempt(fn (): int => $call->handle($model, $roundKey, $this->actorId($request)));

        return $this->done(trans_choice('{0} Nobody to call.|{1} :count person asked to play.|[2,*] :count people asked to play.', $addressed));
    }
}
