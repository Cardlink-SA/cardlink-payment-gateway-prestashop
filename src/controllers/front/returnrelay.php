<?php

/**
 * Cardlink Checkout - A Payment Module for PrestaShop 1.7
 *
 * Payment Return Relay Controller
 *
 * The payment gateway returns the customer to the store with a cross-site POST.
 * Under the default SameSite=Lax cookie policy the browser does not send the
 * store session cookie on a cross-site POST, so the response controller would
 * not see the shopper's original session (cart/login).
 *
 * This relay receives that cross-site POST without touching the session cookie,
 * then forwards the signed gateway response to the response controller as a
 * SAME-ORIGIN POST (an auto-submitting form). The Lax cookie IS sent on that
 * same-origin request, so the response controller runs with the real session -
 * without having to relax the cookie to SameSite=None. This mirrors the native
 * "transparent redirect" pattern (as used by Magento's PayPal integration).
 *
 * @author Cardlink S.A. <ecommerce_support@cardlink.gr>
 * @license https://www.gnu.org/licenses/old-licenses/gpl-2.0.html
 */

class Cardlink_CheckoutReturnrelayModuleFrontController extends ModuleFrontController
{
    public $ssl = true;
    public $auth = false;
    public $guestAllowed = true;

    public function initContent()
    {
        // Do not let this cookie-less request write a session cookie: PrestaShop
        // would otherwise start a new, empty session and Set-Cookie it, which
        // would overwrite the shopper's real session cookie in the browser.
        if (isset($this->context->cookie) && method_exists($this->context->cookie, 'disallowWriting')) {
            $this->context->cookie->disallowWriting();
        }

        // Forward exactly the fields the gateway sent (the signed response). Prefer
        // POST; fall back to GET for a gateway that returns via GET.
        $fields = (!empty($_POST) && is_array($_POST)) ? $_POST : (is_array($_GET) ? $_GET : []);

        // Preserve the secure key on the query string and mark this as a relayed
        // (same-origin) request so the response controller keeps SameSite=Lax.
        $key = Tools::getValue('key', '');
        $params = ['relay' => 1];
        if (is_string($key) && $key !== '') {
            $params['key'] = $key;
        }
        $action = $this->context->link->getModuleLink(
            \Cardlink_Checkout\Constants::MODULE_NAME,
            'response',
            $params,
            true
        );

        // Build the hidden inputs, HTML-escaping every name and value so a crafted
        // field cannot inject markup into this page.
        $inputs = '';
        foreach ($fields as $name => $value) {
            if (!is_scalar($value)) {
                continue;
            }
            if ($name === 'relay' || $name === 'key') {
                continue;
            }
            $inputs .= '<input type="hidden" name="'
                . $this->escapeAttr($name)
                . '" value="'
                . $this->escapeAttr($value)
                . '">' . "\n";
        }

        $safeAction = $this->escapeAttr($action);

        if (!headers_sent()) {
            // Drop any session cookie PrestaShop queued for this cookie-less
            // request so the shopper's real cookie is not overwritten.
            header_remove('Set-Cookie');
            header('Content-Type: text/html; charset=UTF-8');
            header('Cache-Control: no-store');
            header('Referrer-Policy: no-referrer');
        }

        echo '<!DOCTYPE html><html><head><meta charset="UTF-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<title>Processing payment…</title></head><body>'
            . '<form id="cardlink_relay" action="' . $safeAction . '" method="post">'
            . $inputs
            // The button is always rendered (not inside <noscript>) so the return
            // still works when an inline-script CSP blocks the auto-submit below:
            // with scripting enabled the <noscript> fallback would stay hidden and
            // leave the shopper stuck. When the script runs it submits immediately.
            . '<p>Completing your payment…</p>'
            . '<button type="submit">Continue</button>'
            . '</form>'
            . '<script>document.getElementById("cardlink_relay").submit();</script>'
            . '</body></html>';
        exit;
    }

    /**
     * Escape a value for an HTML attribute without assuming a character set.
     *
     * htmlspecialchars(..., 'UTF-8') returns an empty string for input that is not
     * valid UTF-8, which would silently blank a digest-covered field (for example
     * a gateway message in a non-UTF-8 charset) and break the signature on the
     * forwarded request. Replacing only the five HTML-significant ASCII bytes
     * preserves every other byte exactly, and the browser decodes the entities
     * back to the original bytes when it submits the form.
     *
     * @param mixed $value
     * @return string
     */
    private function escapeAttr($value)
    {
        return str_replace(
            ['&', '"', '\'', '<', '>'],
            ['&amp;', '&quot;', '&#039;', '&lt;', '&gt;'],
            (string) $value
        );
    }
}
