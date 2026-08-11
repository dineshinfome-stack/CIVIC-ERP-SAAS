<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * Phase A Task 6 (docs/erp/phase-a/test-environment.md "Legacy tests"):
 * this was the Laravel-scaffold boilerplate ("assertStatus(200) on GET /"),
 * asserting a Laravel-default assumption that was never actually true for
 * this application. `Modules\Subdomain\Http\Middleware\SubdomainCheck` gates
 * every request by comparing the request's host against `getDomain()` (the
 * app's configured root/main domain, falling back to the literal string
 * 'worksuite-saas.test' when no `$_SERVER['SERVER_NAME']` or
 * `app.main_domain_name` config is set - both true in a plain HTTP test).
 * A test client's default host ('localhost', from Laravel's own
 * TestCase::$baseUrl) never matches that fallback, so `front.home` (the
 * named route behind `GET /`) legitimately falls through to
 * SubdomainCheck::companyNotFound() - a real, intentional, unauthenticated
 * response (a custom HTTP 325 status, with its own dedicated
 * resources/views/errors/325.blade.php view) for "this host isn't a
 * recognized company subdomain or the configured root domain," not a bug
 * and not a redirect. This test now proves that real guard actually fires
 * for an unrecognized host, instead of asserting a status code this
 * multi-tenant application never returns for a bare `GET /` under test
 * conditions.
 */
class ExampleTest extends TestCase
{
    public function test_a_request_to_an_unrecognized_host_is_met_with_the_company_not_found_gate(): void
    {
        $response = $this->get('/');

        $response->assertStatus(325);
    }

    public function test_the_company_not_found_response_offers_signup_and_forgot_company_links(): void
    {
        $response = $this->get('/');

        // SubdomainCheck::companyNotFound() builds these as real, absolute
        // links for the actual configured root domain - proving the gate
        // renders a genuinely useful recovery page, not just a bare status
        // code.
        $response->assertHeader('signup');
        $response->assertHeader('forgot-company');
    }
}
