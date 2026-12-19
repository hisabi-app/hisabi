<?php

namespace App\Domains\User\Services;

use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class UserService
{
    /**
     * Changes only what's given: null leaves a field as it is.
     */
    public function updateProfile(
        int $id,
        ?string $name = null,
        ?string $email = null,
        ?string $password = null,
        ?string $currentPassword = null,
    ): User {
        $user = User::findOrFail($id);

        $updateData = [];

        if ($name !== null) {
            $updateData['name'] = $name;
        }

        if ($email !== null) {
            $updateData['email'] = $email;
        }

        if (!empty($password)) {
            // Verify current password before allowing password change
            if ($currentPassword === null || !Hash::check($currentPassword, $user->password)) {
                throw ValidationException::withMessages([
                    'currentPassword' => ['The current password is incorrect.'],
                ]);
            }

            $updateData['password'] = Hash::make($password);
        }

        $user->update($updateData);

        return $user->fresh();
    }
}
