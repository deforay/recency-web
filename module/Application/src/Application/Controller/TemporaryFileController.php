<?php

namespace Application\Controller;

use Application\Service\TempFile;
use Laminas\Http\Response;
use Laminas\Mvc\Controller\AbstractActionController;

/** Sends an export or PDF to the session that made it. */
class TemporaryFileController extends AbstractActionController
{
    public function indexAction()
    {
        $name = $this->params()->fromRoute('file');
        $path = TempFile::path($name);
        if ($path === null) {
            return $this->notFoundAction();
        }

        $isPdf = str_ends_with($name, '.pdf');
        $type = $isPdf ? 'application/pdf' : 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';
        /** @var Response $response */
        $response = $this->getResponse();
        $response->getHeaders()
            ->addHeaderLine('Content-Type', $type)
            ->addHeaderLine('Content-Disposition', ($isPdf ? 'inline' : 'attachment') . '; filename="' . $name . '"')
            ->addHeaderLine('Content-Length', (string) filesize($path))
            ->addHeaderLine('Cache-Control', 'private, no-store')
            ->addHeaderLine('X-Content-Type-Options', 'nosniff');
        $response->setContent(file_get_contents($path));
        return $response;
    }
}
