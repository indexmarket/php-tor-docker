<?php
$targetOrigin = 'https://indexmarket.cfd';

if (!function_exists('curl_init')) {
    http_response_code(500);
    exit('PHP cURL extension is required.');
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$currentPath = '/';

if (isset($_GET['p']) && $_GET['p'] !== '') {
    $decodedP = urldecode((string) $_GET['p']);
    $currentPath = '/' . ltrim($decodedP, '/');
}

$fullQueryCheck = $_SERVER['QUERY_STRING'] ?? '';
$isLogoutRequest = (bool) preg_match('/logout|signout/i', $currentPath . '?' . $fullQueryCheck);

if (!$isLogoutRequest && preg_match('#^/(seller|user|admin)/(?:index\.php)?$#i', $currentPath, $m)) {
    $currentPath = '/' . strtolower($m[1]) . '/dashboard.php';
}

$currentDir = rtrim(dirname($currentPath), '/');
$currentDir = ($currentDir === '' || $currentDir === '.') ? '/' : $currentDir . '/';

$extraQuery = $_GET;
unset($extraQuery['p']);
$queryString = !empty($extraQuery) ? http_build_query($extraQuery) : '';

function sendUpstreamRequest(string $url, string $targetOrigin, string $method, string $rawBody, array &$responseHeaders)
{
    $responseHeaders = [];
    $forwardHeaders = [];
    foreach (['HTTP_ACCEPT', 'HTTP_ACCEPT_LANGUAGE', 'CONTENT_TYPE', 'HTTP_X_REQUESTED_WITH'] as $hKey) {
        if (!empty($_SERVER[$hKey])) {
            $headerName = str_replace('_', '-', substr($hKey, 5));
            $forwardHeaders[] = $headerName . ': ' . $_SERVER[$hKey];
        }
    }
    $forwardHeaders[] = 'Origin: ' . $targetOrigin;
    $forwardHeaders[] = 'Referer: ' . $url;
    if (!empty($_SERVER['HTTP_COOKIE'])) {
        $forwardHeaders[] = 'Cookie: ' . $_SERVER['HTTP_COOKIE'];
    }

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_TIMEOUT        => 30,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_CUSTOMREQUEST  => $method,
        CURLOPT_HTTPHEADER     => $forwardHeaders,
        CURLOPT_USERAGENT      => $_SERVER['HTTP_USER_AGENT'] ?? 'Mozilla/5.0',
        CURLOPT_HEADERFUNCTION => function ($curl, $headerLine) use (&$responseHeaders) {
            $len = strlen($headerLine);
            $parts = explode(':', $headerLine, 2);
            if (count($parts) === 2) {
                $name  = strtolower(trim($parts[0]));
                $value = trim($parts[1]);
                $responseHeaders[$name][] = $value;
            }
            return $len;
        },
    ]);

    if (in_array($method, ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
        if (!empty($_POST) && empty($_FILES) && stripos($_SERVER['CONTENT_TYPE'] ?? '', 'application/x-www-form-urlencoded') !== false) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($_POST));
        } elseif ($rawBody !== '') {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $rawBody);
        }
    }

    $body = curl_exec($ch);
    $err  = curl_error($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    return [$body, $err, $code];
}

function normalizeTargetPath(string $rawPath, string $currentDir): string
{
    $p = preg_replace('#^(https?:)?//indexmarket\.cfd#i', '', trim($rawPath));
    if ($p === '' || $p === 'index.php' || $p === './index.php' || $p === '../index.php') {
        return '/';
    }
    if ($p[0] !== '/') {
        $p = $currentDir . ltrim($p, './');
    }
    if (preg_match('#^/(seller|user|admin)/(?:index\.php)?$#i', $p, $m)) {
        return '/' . strtolower($m[1]) . '/dashboard.php';
    }
    return $p;
}

if ($isLogoutRequest) {
    $logoutUrl = $targetOrigin . $currentPath . ($queryString !== '' ? '?' . $queryString : '');
    $tmpHeaders = [];
    sendUpstreamRequest($logoutUrl, $targetOrigin, 'GET', '', $tmpHeaders);

    if (!empty($_COOKIE) && is_array($_COOKIE)) {
        foreach ($_COOKIE as $cName => $cVal) {
            if (is_string($cName) && $cName !== '' && !preg_match('/[=;,\s]/', $cName)) {
                header('Set-Cookie: ' . $cName . '=; expires=Thu, 01 Jan 1970 00:00:00 GMT; path=/; SameSite=Lax', false);
            }
        }
    }

    http_response_code(302);
    header('Location: /');
    exit;
}

$targetUrl = $targetOrigin . $currentPath . ($queryString !== '' ? (strpos($currentPath, '?') === false ? '?' : '&') . $queryString : '');
$rawBody = file_get_contents('php://input');
$responseHeaders = [];

[$body, $curlError, $statusCode] = sendUpstreamRequest($targetUrl, $targetOrigin, $method, $rawBody, $responseHeaders);

if ($body !== false && $statusCode === 404 && preg_match('#^/(seller|user|admin)/(?:index\.php)?$#i', $currentPath, $fm)) {
    $dashPath = '/' . strtolower($fm[1]) . '/dashboard.php';
    $dashUrl  = $targetOrigin . $dashPath . ($queryString !== '' ? '?' . $queryString : '');
    $dashHeaders = [];
    [$dashBody, , $dashCode] = sendUpstreamRequest($dashUrl, $targetOrigin, 'GET', '', $dashHeaders);
    if ($dashBody !== false && $dashCode < 400) {
        $body = $dashBody;
        $statusCode = $dashCode;
        $responseHeaders = $dashHeaders;
        $currentPath = $dashPath;
        $currentDir = '/' . strtolower($fm[1]) . '/';
    }
}

if ($body === false) {
    http_response_code(502);
    exit('Gateway Error: ' . htmlspecialchars($curlError, ENT_QUOTES, 'UTF-8'));
}

if (!empty($responseHeaders['set-cookie'])) {
    foreach ($responseHeaders['set-cookie'] as $cookie) {
        $cleanCookie = preg_replace('/;\s*Domain=[^;]+/i', '', $cookie);
        $cleanCookie = preg_replace('/;\s*Secure/i', '', $cleanCookie);
        $cleanCookie = preg_replace('/;\s*SameSite=[^;]+/i', '; SameSite=Lax', $cleanCookie);
        header('Set-Cookie: ' . $cleanCookie, false);
    }
}

if (!empty($responseHeaders['location'][0])) {
    $nextPath = normalizeTargetPath($responseHeaders['location'][0], $currentDir);
    if ($nextPath === '/') {
        http_response_code(302);
        header('Location: /');
        exit;
    }
    $parts = explode('?', $nextPath, 2);
    $pVal = rawurlencode($parts[0]);
    $qVal = isset($parts[1]) ? '&' . $parts[1] : '';
    http_response_code(302);
    header('Location: /index.php?p=' . $pVal . $qVal);
    exit;
}

http_response_code($statusCode >= 500 ? 200 : $statusCode);
$contentType = $responseHeaders['content-type'][0] ?? 'text/html; charset=UTF-8';
header('Content-Type: ' . $contentType);

if (stripos($contentType, 'text/html') !== false) {
    $rewriteScript = '<script>
    (function(){
      const targetOrigin = ' . json_encode($targetOrigin) . ';
      const currentDir = ' . json_encode($currentDir) . ';
      const currentPath = ' . json_encode($currentPath) . ';

      function resolveTarget(raw) {
        if (!raw || typeof raw !== "string") return null;
        raw = raw.trim();
        if (
          raw === "" ||
          raw.startsWith("#") ||
          raw.startsWith("javascript:") ||
          raw.startsWith("mailto:") ||
          raw.startsWith("tel:") ||
          raw.startsWith("data:") ||
          raw.startsWith("blob:") ||
          raw.includes("/index.php?p=") ||
          raw.includes("index.php?p=") ||
          raw.startsWith("?p=")
        ) {
          return null;
        }

        if (raw.startsWith(targetOrigin)) {
          raw = raw.slice(targetOrigin.length);
        } else if (/^https?:\/\//i.test(raw)) {
          return null;
        }

        if (raw === "index.php" || raw === "./index.php" || raw === "../index.php") {
          return "/";
        }

        let fullPath;
        if (raw.startsWith("?")) {
          const baseClean = currentPath.split("?")[0];
          fullPath = baseClean + raw;
        } else if (raw.startsWith("/")) {
          fullPath = raw;
        } else {
          const baseUrl = new URL(currentDir, "https://dummy.local");
          const resolved = new URL(raw, baseUrl);
          fullPath = resolved.pathname + resolved.search;
        }

        if (/logout|signout/i.test(fullPath) && !/\.(css|js|png|jpg|jpeg|gif|svg|woff2?)$/i.test(fullPath)) {
          return fullPath;
        }

        fullPath = fullPath.replace(/^\/(seller|user|admin)\/(?:index\.php)?(\?.*)?$/i, "/$1/dashboard.php$2");
        return fullPath;
      }

      function toHref(raw) {
        const target = resolveTarget(raw);
        if (!target) return null;
        if (target === "/") return "/";
        const parts = target.split("?");
        return "/index.php?p=" + encodeURIComponent(parts[0]) + (parts[1] ? "&" + parts[1] : "");
      }

      function rewriteEl(el, attr) {
        const orig = el.getAttribute(attr);
        const next = toHref(orig);
        if (next && next !== orig) {
          el.setAttribute(attr, next);
        }
      }

      function rewriteAll() {
        document.querySelectorAll("a[href]").forEach(function(a) { rewriteEl(a, "href"); });
        document.querySelectorAll("form[action]").forEach(function(f) { rewriteEl(f, "action"); });
      }

      document.addEventListener("click", function(e) {
        const clickable = e.target.closest("a, button, [onclick]");
        if (!clickable) return;
        const href = clickable.getAttribute("href") || "";
        const onclick = clickable.getAttribute("onclick") || "";
        const text = (clickable.textContent || "").trim();

        if (/logout|sign\s*out/i.test(href + " " + onclick) || /^(log\s*out|sign\s*out)$/i.test(text)) {
          e.preventDefault();
          e.stopPropagation();
          const logoutTarget = currentDir.startsWith("/seller") ? "/seller/logout.php" : (currentDir.startsWith("/user") ? "/user/logout.php" : "/logout.php");
          window.location.href = "/index.php?p=" + encodeURIComponent(logoutTarget);
        }
      }, true);

      const origFetch = window.fetch;
      window.fetch = function(input, init) {
        try {
          if (typeof input === "string") {
            const mapped = toHref(input);
            if (mapped) input = mapped;
          } else if (input && typeof input.url === "string") {
            const mapped = toHref(input.url);
            if (mapped) input = new Request(mapped, input);
          }
        } catch (e) {}
        return origFetch.call(this, input, init);
      };

      const origOpen = XMLHttpRequest.prototype.open;
      XMLHttpRequest.prototype.open = function(method, url) {
        try {
          if (typeof url === "string") {
            const mapped = toHref(url);
            if (mapped) arguments[1] = mapped;
          }
        } catch (e) {}
        return origOpen.apply(this, arguments);
      };

      if (document.readyState === "loading") {
        document.addEventListener("DOMContentLoaded", rewriteAll);
      } else {
        rewriteAll();
      }

      const observer = new MutationObserver(function() {
        rewriteAll();
      });
      observer.observe(document.documentElement, { childList: true, subtree: true });
    })();
    </script>';

    if (stripos($body, '</body>') !== false) {
        $body = str_ireplace('</body>', $rewriteScript . '</body>', $body);
    } else {
        $body .= $rewriteScript;
    }
}

echo $body;
