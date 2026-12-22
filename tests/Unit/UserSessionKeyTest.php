<?php

namespace Tests\Unit;

use App\Models\User;
use PHPUnit\Framework\TestCase;

class UserSessionKeyTest extends TestCase
{
    public function test_pos_active_store_session_key_is_scoped_by_company_and_user(): void
    {
        $userA = new User;
        $userA->forceFill(['id' => 10, 'company_id' => 3]);

        $userB = new User;
        $userB->forceFill(['id' => 11, 'company_id' => 3]);

        $otherCompanyUser = new User;
        $otherCompanyUser->forceFill(['id' => 10, 'company_id' => 4]);

        $this->assertSame('pos_active_store_id_3_10', $userA->posActiveStoreSessionKey());
        $this->assertSame('pos_active_store_id_3_11', $userB->posActiveStoreSessionKey());
        $this->assertSame('pos_active_store_id_4_10', $otherCompanyUser->posActiveStoreSessionKey());

        $this->assertNotSame($userA->posActiveStoreSessionKey(), $userB->posActiveStoreSessionKey());
        $this->assertNotSame($userA->posActiveStoreSessionKey(), $otherCompanyUser->posActiveStoreSessionKey());
    }
}
