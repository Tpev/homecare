# The Aging Well Review

Open `/admin/tools/aging-well-review` with an active administrator account. The link opens a blank preview for each teammate. Choose **See a sample report** for a fictional household in Wake County. The sample uses illustrative quotes, with no transfer of the example answers into a new review.

The current release is an admin preview. The PDFs below illustrate the intended family experience. Their public launch notes do not apply to this release. The questionnaire, styles and social image live outside the web root and require the same administrator session as the page. Keep the preview out of public navigation, search listings and sitemaps.

- [Product and decision guide](aging-well-review-guide.pdf) includes a clickable topic index on page 11, both perspectives for all 42 domains, and private records on pages 59 and 60.
- [June’s full report](aging-well-review-example.pdf) was printed from the working sample with Chromium on US Letter paper. The Family and Clinician buttons build shorter views for separate printing.

## Content boundaries

Keep the questionnaire and personal report in the browser. Do not send profile data, answers or activity to analytics or lead systems. The encrypted file includes private topics and contact notes. Printing, saving a PDF and opening third-party links each have different privacy implications. Review all copies with the person concerned.

The tool uses original planning questions. The domains draw on [CMS wellness visit guidance](https://www.cms.gov/medicare/coverage/preventive-services/medicare-wellness-visits/annual-wellness-visit) and [WHO integrated care guidance](https://www.who.int/publications/i/item/9789240103726). The local referral approach follows [North Carolina options counseling](https://www.ncdhhs.gov/divisions/aging/information-and-options-counseling). These references do not validate or endorse this tool. The duration is an estimate. Clinical, safeguarding and older-adult usability review remain appropriate before making clinical or measured performance claims.

## Maintaining the review

- In `resources/aging-well/modules/domains.js`, keep the stable IDs, stored option text and domain order compatible with saved files. Changes that break compatibility require migration. Review the priority of intersecting follow-up rules in `model.js`, especially urgent responses.
- Keep the county and state directory in `app/Support/AgingWellResources.php` in sync with the public Blade groups and the matching conditions in `guidance.js`. Recheck phone numbers, eligibility wording and first-party sources before expanding a service area.
- Keep optional medical details in `medical.js` and insurance and estate planning details in `records.js`. The private overview, topic statuses and comparison use `fullFindings`. Keep the original answers for the two shorter editions. Never derive urgency from blank optional fields.
- Recheck print privacy when changing the profile, plan, notes or report. The shorter copies should contain no typed names, raw dates of birth, costs from the budget, personal notes, private records or private domain answers. The print renderer in `book.js` reads only the selected edition. Verify page numbers and links on portrait Letter and A4, with both an empty review and a full medicine list.
- Reprint the sample and update the decision guide when changing advice or mappings. Use synthetic entries for all screenshots and tests.

## Verification

Run the following checks from the repository root.

```sh
php artisan test tests/Feature/Marketing/AgingWellReviewTest.php
node --test tests/js/aging-well*.test.mjs
php artisan test tests/Feature/Deployment/AtomicDeploymentScriptTest.php
bash deploy.sh --check-prepaid-release .
```

The browser scenarios are in `tests/e2e/specs/aging-well-review.spec.ts`. Use the project Playwright setup or an isolated local instance with the test admin account. Follow the repository's deployment instructions before committing or pushing protected changes.

The December 2026 audit exercised the complete 42-area path, nested conditions, calendar estimates, personal task dates, saved files, filtered copies, mobile text enlargement and immediate guidance in Chromium, Firefox and WebKit. It caught an identifier collision on the home form, a date-input difference in WebKit, and scroll movement when a late follow-up was selected. Regression checks cover these cases.
