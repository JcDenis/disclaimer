<?php

declare(strict_types=1);

namespace Dotclear\Plugin\disclaimer;

use ArrayObject;
use Dotclear\App;
use Dotclear\Helper\Network\Http;
use Dotclear\Helper\Network\UrlHandler as HelperHandler;

/**
 * @brief       disclaimer frontend URL handler class.
 * @ingroup     disclaimer
 *
 * @author      Jean-Christian Denis (author)
 * @copyright   GPL-2.0 https://www.gnu.org/licenses/gpl-2.0.html
 */
class UrlHandler
{
    /**
     * URL types never served behind the disclaimer.
     *
     * Plugins can complete this list with the behavior "disclaimerExcludedUrlTypes".
     *
     * @var     array<int, string>  EXCLUDED_URL_TYPES
     */
    public const EXCLUDED_URL_TYPES = [
        'ApiServer',
        'feed',
        'noodles_file',
        'simplyFavicon',
        'trackback',
        'webmention',
        'xmlrpc',
    ];

    /**
     * Extensions of the files served by plugins through an URL type (style sheets, scripts, images).
     *
     * @var     array<int, string>  ASSETS_EXTENSIONS
     */
    public const ASSETS_EXTENSIONS = [
        'css',
        'gif',
        'ico',
        'jpg',
        'js',
        'png',
        'svg',
        'webp',
    ];

    /**
     * Remove public callbacks (and serve disclaimer css)
     *
     * @param  null|string $args URL argument
     */
    public static function overwriteCallbacks(?string $args): void
    {
        if ($args == 'disclaimer.css') {
            App::url()::serveDocument('disclaimer.css', 'text/css', false);
            exit;
        }
    }

    /**
     * Check disclaimer
     */
    public static function publicBeforeDocumentV2(): void
    {
        if (!App::blog()->isDefined()) {
            return;
        }

        # Test user-agent to see if it is a bot
        if (!My::settings()->getBool('disclaimer_bots_unactive', false)) {
            $bots_agents = My::settings()->getStr('disclaimer_bots_agents', false);
            $bots_agents = $bots_agents === '' ? My::DEFAULT_BOTS_AGENTS : explode(';', $bots_agents);
            $user_agent  = isset($_SERVER['HTTP_USER_AGENT']) && is_string($_SERVER['HTTP_USER_AGENT']) ? $_SERVER['HTTP_USER_AGENT'] : '';

            $is_bot = false;
            foreach ($bots_agents as $bot) {
                // An empty entry must not match every user agent
                $bot = trim($bot);
                if ($bot !== '' && $user_agent !== '' && stripos($user_agent, $bot) !== false) {
                    $is_bot = true;

                    break;
                }
            }

            if ($is_bot) {
                return;
            }
        }

        # Set default-templates path for disclaimer files
        $tplset = App::themes()->getDefine(App::blog()->settings()->get('system')->getStr('theme', false))->get('tplset');
        if (!is_string($tplset) || empty($tplset) || !is_dir(implode(DIRECTORY_SEPARATOR, [My::path(), 'default-templates', $tplset]))) {
            $tplset = App::config()->defaultTplset();
        }
        App::frontend()->template()->appendPath(implode(DIRECTORY_SEPARATOR, [My::path(), 'default-templates', $tplset]));

        # New URL handler
        $urlHandler = new HelperHandler();
        $urlHandler->setMode(App::url()->getMode());
        $urlHandler->registerDefault(self::overwriteCallbacks(...));

        # Remove all URLs representations
        foreach (App::url()->getTypes() as $k => $v) {
            $urlHandler->register(
                $k,
                $v['url'],
                $v['representation'],
                self::overwriteCallbacks(...)
            );
        }

        # Get type
        $urlHandler->getDocument();
        $type = $urlHandler->getType();
        unset($urlHandler);

        # Excluded URL types (API, …) are served as usual
        $excluded_types = new ArrayObject(self::EXCLUDED_URL_TYPES);
        App::behavior()->callBehavior('disclaimerExcludedUrlTypes', $excluded_types);
        if (in_array($type, $excluded_types->getArrayCopy(), true) || self::isAssetType($type)) {
            return;
        }

        # Start session if not
        App::session()->start();

        # User say "disagree" so go away
        if (isset($_POST['disclaimerdisagree'])) {
            App::session()->destroy();
            $redir = My::settings()->getStr('disclaimer_redir', false);
            if (!preg_match('#^https?://#i', $redir) || filter_var($redir, FILTER_VALIDATE_URL) === false) {
                $redir = 'https://www.dotclear.org';
            }
            Http::redirect($redir);
            exit;
        # User say or said yes
        } elseif (isset($_POST['disclaimeragree'])
            || in_array(App::session()->get('sess_blog_disclaimer'), [1, '1'], true)
        ) {
            App::session()->set('sess_blog_disclaimer', 1);

            return;
        # User never said agree
        } else {
            App::session()->set('sess_blog_disclaimer', 0);
            App::url()::serveDocument('disclaimer.html', 'text/html', false);
            exit;
        }
    }

    /**
     * Check if an URL type serves a file (epc.css, noodles.js, ...) used by pages, disclaimer page included.
     *
     * Only the registered URL of the type is checked, never the requested one:
     * an entry with an URL like "post/something.css" must stay behind the disclaimer.
     *
     * @param  string $type The URL type
     */
    private static function isAssetType(string $type): bool
    {
        return in_array(strtolower(pathinfo(App::url()->getBase($type), PATHINFO_EXTENSION)), self::ASSETS_EXTENSIONS, true);
    }
}
