<?php

namespace Tests\Feature;

use App\Mail\DriverCreatedByCompanyMail;
use App\Models\Company;
use App\Models\User;
use Tests\TestCase;

class DriverCreatedByCompanyMailTest extends TestCase
{
    public function test_welcome_mail_sends_the_chauffeur_to_the_chauffeur_login_with_the_temporary_password(): void
    {
        $driver = new User(['first_name' => 'Salarie', 'email' => 'salarie@example.test']);
        $company = new Company(['legal_name' => 'QA Transport SAS']);

        $html = (new DriverCreatedByCompanyMail($driver, $company, 'Tmp-Pass-12345'))->render();

        // Each account type has its own login page; a chauffeur lands on his, not the client's.
        $this->assertStringContainsString('/chauffeur/connexion', $html);
        $this->assertStringNotContainsString('href="'.config('app.frontend_url').'/connexion"', $html);
        $this->assertStringContainsString('Tmp-Pass-12345', $html);
        $this->assertStringContainsString('QA Transport SAS', $html);
    }
}
