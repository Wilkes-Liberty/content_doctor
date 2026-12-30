import { expect, test, type Page } from '@playwright/test';

const user = process.env.CONTENT_DOCTOR_USER || 'admin';
const password = process.env.CONTENT_DOCTOR_PASS || 'admin';

async function login(page: Page): Promise<void> {
  await page.goto('/user/login');
  await page.locator('#edit-name').fill(user);
  await page.locator('#edit-pass').fill(password);
  await page.getByRole('button', { name: 'Log in' }).click();
  await expect(page).not.toHaveURL(/\/user\/login/);
}

async function openReport(page: Page): Promise<void> {
  await page.goto('/admin/content/content-doctor');
  await expect(page.locator('.content-doctor-filters')).toBeVisible();
}

test.describe('Content Doctor reviewer chrome', () => {
  test('keyboard-only review at 320px keeps filters stacked and focused', async ({ page }) => {
    await page.setViewportSize({ width: 320, height: 720 });
    await login(page);
    await openReport(page);
    const filters = page.locator('.content-doctor-filters');
    await expect(filters).toBeVisible();
    const direction = await filters.evaluate((element) => getComputedStyle(element).flexDirection);
    expect(direction).toBe('column');
    const title = filters.getByLabel(/content title/i);
    await title.focus();
    await expect(title).toBeFocused();
    const outline = await title.evaluate((element) => {
      const style = getComputedStyle(element);
      return `${style.outlineWidth} ${style.outlineStyle}`;
    });
    expect(outline).toMatch(/2px\s+solid/);
    for (const label of [
      'Content revision ID',
      'Finding',
      'Review priority',
      'Embedded content',
    ]) {
      await page.keyboard.press('Tab');
      await expect(filters.getByLabel(label, { exact: true })).toBeFocused();
    }
    await page.keyboard.press('Tab');
    const apply = page.getByRole('button', { name: 'Run diagnostics' });
    await expect(apply).toBeFocused();
    await page.keyboard.press('Enter');
    await expect(page.locator('.content-doctor-results')).toBeVisible();
  });

  test('Help and Tour never save a correction', async ({ page }) => {
    await login(page);
    await page.goto('/admin/help/topic/content_doctor.setup');
    await expect(page.getByText('Running diagnostics leaves your content unchanged')).toBeVisible();
    await page.locator('details').filter({ hasText: 'Review before editing' }).locator('summary').click();
    await expect(page.getByText('never saves a correction')).toBeVisible();
    await page.locator('details').filter({ hasText: 'Verify the revision' }).locator('summary').click();
    await expect(page.getByText('Approval never publishes')).toBeVisible();
    await expect(page.getByRole('button', { name: 'Save unpublished draft' })).toHaveCount(0);
    await openReport(page);
    const html = await page.content();
    expect(html).toContain('Narrow the list');
    await expect(page.getByRole('button', { name: 'Save unpublished draft' })).toHaveCount(0);
    const review = page.getByRole('link', { name: /Review / }).first();
    await expect(review).toBeVisible();
    await review.click();
    await expect(page.getByRole('button', { name: 'Save unpublished draft' })).toHaveCount(0);
    const reviewHtml = await page.content();
    expect(reviewHtml).toMatch(/Check the field and source|content-doctor-findings|content-doctor-comparison/);
  });

  test('reduced motion disables sticky comparison', async ({ page }) => {
    await page.emulateMedia({ reducedMotion: 'reduce' });
    await page.setViewportSize({ width: 1280, height: 900 });
    await login(page);
    await page.goto('/admin/content/content-doctor');
    const review = page.getByRole('link', { name: /Review Cycle routes/ });
    await expect(review).toBeVisible();
    await review.click();
    const comparison = page.locator('.content-doctor-comparison > div').first();
    await expect(comparison).toBeVisible();
    const position = await comparison.evaluate((element) => getComputedStyle(element).position);
    expect(position).toBe('static');
    await expect(page.locator('.content-doctor-comparison iframe')).toHaveCount(0);
    await expect(page.getByRole('button', { name: 'Save unpublished draft' })).toHaveCount(0);
  });
});
