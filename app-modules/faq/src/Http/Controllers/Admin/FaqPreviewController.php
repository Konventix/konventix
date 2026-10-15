<?php

declare(strict_types=1);

namespace Konventix\Faq\Http\Controllers\Admin;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Konventix\Faq\Http\Controllers\Admin\Concerns\ScopesToOperator;
use Konventix\Faq\Support\FaqMarkdown;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Rules\VisibleBrand;

/**
 * The editor's preview: the answer rendered through the same Markdown
 * pipeline as the public page, so what the editor shows is what readers get.
 */
final class FaqPreviewController
{
    use ScopesToOperator;

    public function __invoke(Request $request, ActionDispatcher $dispatcher, FaqMarkdown $markdown): JsonResponse
    {
        $this->requireManageEntries($dispatcher);
        $data = $request->validate(['brand_id' => ['required', 'ulid', new VisibleBrand], 'answer' => ['present', 'string', 'max:20000']]);
        $this->ensureOperatorOwns($data['brand_id']);

        return response()->json(['html' => $markdown->toHtml($data['answer'], $data['brand_id'])]);
    }
}
