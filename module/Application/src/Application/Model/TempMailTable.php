<?php

namespace Application\Model;

use Laminas\Db\Adapter\Adapter;
use Laminas\Db\TableGateway\AbstractTableGateway;
use Laminas\Session\Container;
use Laminas\Db\Sql\Sql;
/*
 * To change this license header, choose License Headers in Project Properties.
 * To change this template file, choose Tools | Templates
 * and open the template in the editor.
 */

/**
 * Description of Countries
 *
 * @author amit
 */
class TempMailTable extends AbstractTableGateway
{

    protected $table = 'temp_mail';
    protected $adapter;

    public function __construct(Adapter $adapter)
    {
        $this->adapter = $adapter;
    }

    public function insertTempMailDetails($to, $subject, $message, $fromMail, $fromName, $cc, $bcc, $attachment)
    {
        $data = array(
            'message' => $message,
            'from_mail' => $fromMail,
            'to_email' => $to,
            'cc' => $cc,
            'bcc' => $bcc,
            'subject' => $subject,
            'from_full_name' => $fromName,
            'attachment' => $attachment,
        );
        if (trim($to) != "") {
            $this->insert($data);
        }
        return $this->lastInsertValue;
    }
    /** The file names that the emails in the queue still need. */
    public function pendingAttachments(): array
    {
        $names = [];
        foreach ($this->select(['status' => 'pending']) as $mail) {
            $names[] = basename((string) $mail['attachment']);
        }
        return $names;
    }
    public function deleteTempMail($id)
    {
        $this->delete(['temp_id' => (int) $id]);
    }
    public function updateTempMailStatus($id)
    {

        $data = array(
            'status' => 'not-sent'
        );
        $this->update($data, ['temp_id' => (int) $id]);
    }
}
