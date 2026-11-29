/*!
 * SynapseMail
 * Copyright (c) 2026 SynapseCyber.io.
 * Developed by Milad Ahmadipour (https://milad.io).
 *
 * This file is part of SynapseMail, which is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by the Free Software Foundation,
 * either version 3 of the License, or (at your option) any later version. It is distributed WITHOUT
 * ANY WARRANTY; see the GNU General Public License for details: https://www.gnu.org/licenses/
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/* Demo login: fill in the demo account so visitors only press Sign in. */
document.addEventListener('DOMContentLoaded', function () {
  var u = document.getElementById('rcmloginuser'), p = document.getElementById('rcmloginpwd');
  if (u && !u.value) u.value = 'demo';
  if (p && !p.value) p.value = 'demo';
});
