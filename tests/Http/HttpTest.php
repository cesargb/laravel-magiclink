<?php

namespace MagicLink\Test\Http;

use MagicLink\Actions\ResponseAction;
use MagicLink\MagicLink;
use MagicLink\Test\TestCase;

class HttpTest extends TestCase
{
    public function test_http_get_request()
    {
        $magiclink = MagicLink::create(new ResponseAction(function () {
            return 'private content';
        }));

        $magiclink->num_visits = 4;
        $magiclink->save();

        $this->get($magiclink->url)
            ->assertStatus(200)
            ->assertSeeText('private content');

        $magiclink->refresh();

        $this->assertEquals(5, $magiclink->num_visits);
    }

    public function test_http_options_request_has_not_effects()
    {
        $magiclink = MagicLink::create(new ResponseAction(function () {
            return 'private content';
        }));

        $magiclink->num_visits = 4;
        $magiclink->save();

        $this->options($magiclink->url)
            ->assertStatus(200)
            ->assertDontSeeText('private content');

        $magiclink->refresh();

        $this->assertEquals(4, $magiclink->num_visits);
    }

    public function test_http_urlencode_legacy()
    {
        $magiclink = MagicLink::create(new ResponseAction(function () {
            return 'private content';
        }));

        $urlLegacy = str_replace(urlencode(':'), ':', $magiclink->url);

        $this->get($urlLegacy)
            ->assertStatus(200)
            ->assertSeeText('private content');
    }

    public function test_malformed_id_returns_invalid_response()
    {
        $this->get('/magiclink/999:invalid-token')
            ->assertStatus(403);

        $this->head('/magiclink/999:invalid-token')
            ->assertStatus(404);
    }

    public function test_single_use_magiclink_works_exactly_once()
    {
        $magiclink = MagicLink::create(new ResponseAction(function () {
            return 'private content';
        }), null, 1);

        $this->get($magiclink->url)
            ->assertStatus(200)
            ->assertSeeText('private content');

        $this->get($magiclink->url)
            ->assertStatus(403)
            ->assertDontSeeText('private content');

        $magiclink->refresh();

        $this->assertEquals(1, $magiclink->num_visits);
    }
}
