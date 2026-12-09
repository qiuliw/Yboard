<?php

namespace Plugin\RealName\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Plugin;
use Illuminate\Http\Request;
use Plugin\RealName\Models\AccountSession;
use Plugin\RealName\Services\RealNameService;

class SessionLimitController extends Controller
{
    public function show()
    {
        return $this->success([
            'session_limit' => AccountSession::limit(),
        ]);
    }

    public function update(Request $request)
    {
        $data = $request->validate([
            'session_limit' => 'required|integer|min:0|max:100',
        ]);

        $plugin = Plugin::where('code', 'real_name')->first();
        if (!$plugin) {
            return $this->fail([404, '实名插件未安装']);
        }

        $config = RealNameService::pluginConfig();
        $config['login_session_limit'] = (int) $data['session_limit'];
        $plugin->config = json_encode($config);
        $plugin->save();

        return $this->success([
            'session_limit' => (int) $data['session_limit'],
        ]);
    }
}
