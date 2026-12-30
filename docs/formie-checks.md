# Formie submission checks

Use this helper for a new visitor submission that posts to the same page in one request. The browser gets evidence that Formie saved the submission and finalized its uploads before the helper removes them.

## Enable one form

Use Craft 5 with Formie 4.6.2 or a compatible 4.x release. The package requires Formie only for development tests. Installing or updating Craft Modules alone enables no checks.

1. Start on staging. Set a different random `SYNTHETIC_CHECK_TOKEN` in each site's server environment and matching Checkly secret. Keep the token out of templates, URLs, logs, traces and recordings. Redact `X-Synthetic-Check` in proxies and error reporting. Bypass page caches for marked requests.
2. Add this entry **first** in the existing `bootstrap` array in `config/app.php`. Map the Craft site handle to the exact path, including the language prefix, then to the Formie handle. Keep existing bootstrap entries.

```php
'bootstrap' => [
    [
        'class' => \Noo\CraftModules\FormieChecks::class,
        'forms' => [
            'de' => ['/de/soundguide/neuer-eintrag' => 'soundguide'],
        ],
    ],
    // Existing bootstrap entries...
],
```

3. Keep field mapping, consent, submit timing and analytics rules in the site. Skip custom conversion events and external calls whenever `Craft::$app->getRequest()->getHeaders()->has('X-Synthetic-Check')` is true. The helper replaces the value with `[redacted]` before later handlers run. Block the site's analytics endpoints in the browser too.
4. Use Craft's private local temporary upload filesystem, signed cookies and a writable, private `storage/formie-checks` directory on a filesystem that supports file locks. Use a fresh browser context for each check. Payment fields, edits, drafts, staged uploads in separate HTTP requests and multi-step journeys are outside this helper's scope.

## Browser contract

Fail before entering any data if the secret is missing or the GET does not return HTTP 200 and `X-Synthetic-Check-Result: accepted`. The GET sets an HTTP-only signed cookie for the site, path and form. The POST must carry that cookie and the same credential within ten minutes. A browser with the marker but no header is blocked from posting. A request with neither marker nor header is ordinary visitor traffic.

This Playwright example uses an absolute URL so the header stays on the intended origin. Fetching without redirects keeps the secret off the next request. Run with traces and network recording disabled.

```ts
const token = process.env.SYNTHETIC_CHECK_TOKEN;
if (!token) throw new Error("Missing synthetic check credential");

const target = new URL("/de/soundguide/neuer-eintrag", baseURL);
await page.route(target.href, async (route) => {
    const request = route.request();
    if (!["GET", "POST"].includes(request.method())) return route.abort();
    const response = await route.fetch({
        headers: { ...request.headers(), "X-Synthetic-Check": token },
        maxRedirects: 0,
    });
    await route.fulfill({ response });
});
await page.route("**/api/event", route => route.abort());

const result = "x-synthetic-check-result";
const pageResponse = await page.goto(target.href);
expect(pageResponse?.status()).toBe(200);
expect(pageResponse?.headers()[result]).toBe("accepted");

// Fill the site's fields, attach the test file and respect its minimum submit time.
const [post] = await Promise.all([
    page.waitForResponse(r => r.url() === target.href && r.request().method() === "POST"),
    page.locator("form[data-formie-form] button[type=submit]").last().click(),
]);
expect(post.status()).toBeLessThan(400);
expect(post.headers()[result]).toBe("saved");
// Also check the expected redirect and thank-you content.
```

Read the result on the **POST itself**. Formie can show a thank-you page for spam. Only `saved` passes. A workflow spam flag yields `spam`. Early spam rejection, missing finalization, validation errors, incomplete records or mismatched upload counts yield `failed`. Invalid credentials or a mismatched target return 403. Treat any missing result as failure.

## What gets exercised

The POST uses Formie's normal visitor action, CSRF protection, screening, persistence and upload subpaths. Formie receives no delivery intent. The helper also stops queue pushes, immediate mail, integration calls and entry saves in this request. Custom code that contacts external services directly still needs the site guard above.

The helper owns an outer database transaction. It checks the final outcome, the stored row and the number of finalized multipart uploads under `fields`. It then rolls back before sending the response. Uploads and temporary image copies stay in a unique local directory. Formie can check whether names already exist in the configured filesystem. This exercises filename conflicts and promotion without testing remote write permissions or durable commits.

A PHP shutdown handler cleans interrupted requests. If a worker is killed, its database connection rolls back and the next guarded POST on that storage removes abandoned directories whose locks are free. A cleanup failure returns `cleanup-failed` and logs an error. Pause the check and investigate the database transaction and file permissions. Never delete visitor folders or sweep by submitted title or filename.

## Verify and roll back

For Sonic Matter, replace the site's old `registerSyntheticSubmissions()` registration in the same deployment. Keep the tracking filter, entry field mappings, `soundguide-form` check ID, schedule, PNG upload, redirect and German thank-you assertions.

- In a disposable environment with captured mail and queue jobs, submit once as a visitor. Verify normal delivery, entry integration and conversion tracking.
- Run the existing Soundguide check on staging. Verify that only the visitor submission, files and delivery work remain. Repeat with a matching visitor filename, invalid input, a fast spam submission and an interrupted request. Check the response headers and logs for failures.
- Remove the token from the POST after a successful GET. Expect 403 and no submission. A wrong form, site or action must also fail.
- To roll back, pause the submitting check first and let active runs finish. Restore the previous bootstrap and site handler together, then restore the previous package version if needed. Verify the ordinary form before resuming any check. No database migration is required.
