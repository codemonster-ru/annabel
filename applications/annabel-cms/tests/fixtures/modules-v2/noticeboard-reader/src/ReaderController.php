<?php

declare(strict_types=1);

namespace AnnabelExtension\Example\NoticeReader;

use AnnabelExtension\Northstar\Noticeboard\NoticeReader;
use Codemonster\Cms\Modules\Core\Contracts\ModulePublicPage;
use Codemonster\Http\Response;

final readonly class ReaderController
{
    public function __construct(private NoticeReader $notices, private ModulePublicPage $page)
    {
    }

    public function index(): Response
    {
        return $this->page->render('example--notice-reader::index', 'Notice reader', [
            'notice' => $this->notices->visibleMessage() ?? 'No current notice.',
        ]);
    }
}
