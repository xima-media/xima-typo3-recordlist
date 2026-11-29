import { test, expect } from '@playwright/test';
import { loginAsAdmin, openModule } from '../helpers/typo3-backend';
import { trackConsoleErrors, ConsoleErrorTracker } from '../helpers/console-errors';

// The example controller excludes HiddenToggle and Delete for the logged-in user (admin, uid 1)
test.describe('BeUsers Excluded Actions', () => {
  let consoleErrors: ConsoleErrorTracker;
  test.beforeEach(async ({ page }) => {
    consoleErrors = trackConsoleErrors(page);
    await loginAsAdmin(page);
  });
  test.afterEach(() => { consoleErrors.assertNoErrors(); });

  test('excluded actions are not rendered for the own account', async ({ page }) => {
    const contentFrame = await openModule(page, 'example_beusers');
    const ownRow = contentFrame.locator('tr[data-uid="1"]');

    await expect(ownRow).toBeVisible();
    await expect(ownRow.locator('[data-recordlist-actions] a[aria-label="Edit"]')).toHaveCount(1);
    await expect(ownRow.locator('a[data-hidden-toggle]')).toHaveCount(0);
    await expect(ownRow.locator('a[data-delete2]')).toHaveCount(0);
  });

  test('other records keep all actions', async ({ page }) => {
    const contentFrame = await openModule(page, 'example_beusers');
    const otherRow = contentFrame.locator('tr[data-uid="2"]');

    await expect(otherRow).toBeVisible();
    await expect(otherRow.locator('[data-recordlist-actions] a[aria-label="Edit"]')).toHaveCount(1);
    await expect(otherRow.locator('a[data-hidden-toggle]')).toHaveCount(2);
    await expect(otherRow.locator('a[data-delete2]')).toHaveCount(1);
  });
});
