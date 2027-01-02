<?php

declare(strict_types=1);

namespace Application\View\Helper;

use Application\Service\PageCode as Code;
use Laminas\View\Helper\AbstractHelper;

/** Every script block of a page needs it: <script nonce="<?php echo $this->pageCode(); ?>"> */
final class PageCode extends AbstractHelper
{
    public function __invoke(): string
    {
        return Code::value();
    }
}
