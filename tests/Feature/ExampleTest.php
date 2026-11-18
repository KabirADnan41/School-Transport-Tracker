<?php

namespace Tests\Feature;

use Tests\TestCase;

class ExampleTest extends TestCase
{
    /**
     * `/` is not a page of its own: routes/web.php redirects it to the dashboard,
     * which then sends guests to the sign-in page.
     */
    public function test_the_root_url_redirects_to_the_dashboard(): void
    {
        $this->get('/')->assertRedirect('/dashboard');
    }

    public function test_a_guest_who_follows_the_root_redirect_ends_up_at_sign_in(): void
    {
        $this->get('/dashboard')->assertRedirect(route('login'));
        $this->get(route('login'))->assertOk();
    }
}
