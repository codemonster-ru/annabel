<?php

declare(strict_types=1);

namespace AnnabelExtension\Northstar\Noticeboard;

use Codemonster\Cms\Modules\Core\Contracts\ModuleMessages;
use Codemonster\Cms\Modules\Core\Contracts\ModulePublicPage;
use Codemonster\Http\Request;
use Codemonster\Http\Response;

final readonly class NoticeController
{
    private const OWNER = 'northstar/noticeboard';

    public function __construct(
        private NoticeStore $store,
        private ModuleMessages $messages,
        private ModulePublicPage $page,
    ) {
    }

    public function index(): Response
    {
        $values = $this->store->read()['values'];
        $title = $this->messages->get(self::OWNER, 'public.title');
        $heading = $values['enabled'] && trim($values['heading']) !== '' ? $values['heading'] : $title;

        return $this->page->render('northstar--noticeboard::index', $title, [
            'heading' => $heading,
            'notice' => $values['enabled'] ? $values['message'] : $this->messages->get(self::OWNER, 'public.empty'),
            'messageClass' => $values['enabled'] && $values['tone'] === 'important'
                ? 'noticeboard-message noticeboard-important' : 'noticeboard-message',
            'contact' => $values['enabled'] ? $values['contact_extension'] : 0,
            'contactLabel' => $this->messages->get(self::OWNER, 'public.contact'),
        ], ['module/northstar/noticeboard:styles']);
    }

    public function read(): Response
    {
        return Response::json($this->store->read());
    }

    public function write(Request $request): Response
    {
        $values = $request->input('values');
        if ($values['enabled'] && trim($values['message']) === '') {
            return Response::json([
                'errors' => ['message' => [$this->messages->get(self::OWNER, 'errors.message')]],
            ], 422);
        }
        $result = $this->store->save($request->input('expected_revision'), $values);

        return $result === null ? Response::json(['code' => 'revision_changed'], 409) : Response::json($result);
    }
}
