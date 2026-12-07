<?php

namespace Condoedge\Communications\Tests\Feature;

use Condoedge\Communications\Models\CommunicationTemplate;
use Condoedge\Communications\Services\CommunicationHandlers\Layout\DefaultLayoutEmailCommunicable;
use Condoedge\Communications\Tests\TestCase;

/**
 * An email subject is plain text: a variable that returns HTML (`<b>name</b>`) must not reach the inbox with its tags.
 */
class EmailSubjectTest extends TestCase
{
    public function test_the_subject_is_sent_as_plain_text_on_one_line(): void
    {
        $template = new CommunicationTemplate;
        $template->subject = ['en' => "<b>Club&nbsp;Démo &amp; Co</b> :\n your year"];
        $template->content = ['en' => '<p>Body</p>'];

        $mailable = (new DefaultLayoutEmailCommunicable($template))->build();

        $this->assertSame('Club Démo & Co : your year', $mailable->subject);
    }
}
