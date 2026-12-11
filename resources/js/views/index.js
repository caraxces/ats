/*
 * Đăng ký màn hình theo khoá tab (shell.js VIEWS). Mỗi module tự khai báo READY trong file của nó:
 * chưa xong thì tab hiện thông báo "đang chuyển".
 */
import * as dash from './dashboard.js';
import * as jobs from './jobs.js';
import * as leave from './leave.js';
import * as mail from './mail.js';
import * as newhire from './newhire.js';
import * as org from './org.js';
import * as people from './people.js';
import * as pipeline from './pipeline.js';
import * as posts from './posts.js';
import * as schedule from './schedule.js';
import * as settings from './settings.js';

export const SCREENS = {
  dash: { render: dash.renderDashboard, ready: true },
  pipeline: { render: pipeline.renderPipeline, ready: true },
  schedule: { render: schedule.renderSchedule, ready: schedule.READY },
  jobs: { render: jobs.renderJobs, ready: true },
  newhire: { render: newhire.renderNewHires, ready: newhire.READY },
  people: { render: people.renderPeople, ready: people.READY },
  org: { render: org.renderOrg, ready: org.READY },
  leave: { render: leave.renderLeave, ready: leave.READY },
  mail: { render: mail.renderMail, ready: mail.READY },
  policies: { render: posts.renderPolicies, ready: posts.READY },
  notices: { render: posts.renderNotices, ready: posts.READY },
  settings: { render: settings.renderSettings, ready: true },
};
