// The PHP edition serves the widget from files in php/widget/. They have to be what this service serves, so an update of
// the widget package fails here until `npm run php:widget` wrote them again.

import assert from 'node:assert/strict';
import { test } from 'node:test';
import { differences, filesOnDisk, widgetFiles } from '../php/tools/build-widget.mjs';

test('the widget files of the PHP edition are those the service serves', () => {
  assert.deepEqual(differences(widgetFiles(), filesOnDisk()), []);
});
