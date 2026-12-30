<?php

namespace App\Console\Commands;

use App\Actions\RefreshProfile;
use App\Exceptions\InvalidProfileResponse;
use App\Models\Profile;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Number;
use Illuminate\Support\Str;
use OnlyFansAPI\Core\Exceptions\APIException;

#[Signature('profiles:fetch {username : The OnlyFans username} {--fresh : Skip the API cache, which may cost credits}')]
#[Description('Fetch an OnlyFans profile and store it')]
class FetchProfile extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(RefreshProfile $refreshProfile): int
    {
        $username = $this->argument('username');

        if (! preg_match('/^[\w.-]+$/', $username)) {
            $this->components->error('The username may only contain letters, numbers, dots, dashes and underscores.');

            return self::INVALID;
        }

        try {
            $profile = $refreshProfile->handle($username, $this->option('fresh'));
        } catch (APIException|InvalidProfileResponse) {
            $reason = Profile::where('username', Str::lower($username))->value('last_failure_reason');
            $this->components->error("Could not refresh {$username}: {$reason}");

            return self::FAILURE;
        }

        $this->components->twoColumnDetail('Username', $profile->username);
        $this->components->twoColumnDetail('Name', $profile->name ?? '-');
        $this->components->twoColumnDetail('Likes received', Number::format($profile->likes));
        $this->components->twoColumnDetail('Posts / photos / videos', "{$profile->posts_count} / {$profile->photos_count} / {$profile->videos_count}");
        $this->components->twoColumnDetail('Observed at', $profile->observed_at->toIso8601String());
        $this->components->twoColumnDetail('Refreshed at', $profile->last_refreshed_at->toIso8601String());
        $this->components->twoColumnDetail('Peak memory', Number::fileSize(memory_get_peak_usage(true), precision: 1));

        return self::SUCCESS;
    }
}
