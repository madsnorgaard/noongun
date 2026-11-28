<?php

namespace App\Http\Controllers\Channels;

use App\Domain\Channels\ChannelManager;
use App\Domain\Channels\ChannelStatus;
use App\Domain\Channels\Contracts\DescribesSetup;
use App\Domain\Channels\Contracts\Metric;
use App\Domain\Channels\Contracts\MissingPermission;
use App\Domain\Channels\Models\Channel;
use App\Domain\Insights\InsightsConfig;
use App\Domain\Workspaces\CurrentWorkspace;
use App\Http\Controllers\Channels\Concerns\PresentsChannels;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class ChannelController extends Controller
{
    use PresentsChannels;

    public function index(Request $request, ChannelManager $manager, CurrentWorkspace $current): Response
    {
        Gate::authorize('viewAny', Channel::class);

        // Housekeeping that the scheduler also does: accounts that waited too
        // long for a confirmation are removed before the list is shown.
        Channel::discardExpiredPending();

        $channels = Channel::query()->orderBy('platform')->orderBy('display_name')->get();
        $selection = new ConnectSelection($request->session(), $current);
        $canManage = $request->user()?->can('create', Channel::class) ?? false;
        $selectionOpen = $canManage && ! $selection->expired() && $selection->waiting()->isNotEmpty();

        return Inertia::render('channels/Index', [
            'channels' => $channels->map(fn (Channel $channel): array => [
                ...$this->present($channel),
                'missing_permissions' => $this->missingPermissions($manager, $channel),
            ])->all(),
            'selection_open' => $selectionOpen,
            // Shown once after a connect that went straight through or
            // connected nothing. While a choice is open, that page shows it.
            'connect_report' => $canManage && ! $selectionOpen
                ? (new ConnectReport($request->session(), $current))->presentOnce()
                : null,
            'platforms' => array_map(function (string $platform) use ($manager): array {
                $adapter = $manager->adapter($platform);
                $setup = $adapter instanceof DescribesSetup ? $adapter : null;

                return [
                    'name' => $platform,
                    'label' => $this->platformLabel($platform),
                    'missing_settings' => $setup?->missingSettings() ?? [],
                    'setup_steps' => $setup?->setupSteps() ?? [],
                    'redirect_uri' => $setup?->redirectUri(),
                ];
            }, $manager->available()),
            'can' => [
                'manage' => $canManage,
            ],
        ]);
    }

    /**
     * The permissions a connected channel lacks for reading the numbers of
     * its posts and that this instance asks for at a connect, so that the
     * page can name them and say that the channel has to be connected
     * again. A permission the instance does not ask for is a choice of its
     * operator and is explained on the Insights page, not here. Empty when
     * numbers are not read on this instance: nothing is missing then.
     *
     * @return list<array{name: string, metrics: list<string>}>
     */
    private function missingPermissions(ChannelManager $manager, Channel $channel): array
    {
        if ($channel->status !== ChannelStatus::Active || ! InsightsConfig::enabled()) {
            return [];
        }

        $missing = array_filter(
            $manager->metricsReader($channel)?->missingPermissions($channel) ?? [],
            fn (MissingPermission $permission): bool => $permission->requested,
        );

        return array_values(array_map(fn (MissingPermission $permission): array => [
            'name' => $permission->name,
            'metrics' => array_map(fn (Metric $metric): string => $metric->value, $permission->metrics),
        ], $missing));
    }

    /**
     * Disconnects the channel. The row stays, so published posts keep their
     * channel; only the tokens are erased.
     */
    public function destroy(int $channel): RedirectResponse
    {
        // Looked up here, not by route binding: the workspace scope needs the
        // current workspace, which is set after bindings are resolved.
        $channel = Channel::query()->findOrFail($channel);

        Gate::authorize('delete', $channel);

        // A pending channel was never connected: it is discarded, not kept
        // as a disconnected row, unless posts already point at it.
        $channel->isPending() ? $channel->discardPending() : $channel->disconnect();

        $this->toast('success', __(':name is disconnected.', ['name' => $channel->display_name]));

        return to_route('channels.index');
    }
}
