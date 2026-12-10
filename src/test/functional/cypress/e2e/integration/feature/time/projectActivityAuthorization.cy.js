/**
 * OrangeHRM is a comprehensive Human Resource Management (HRM) System that captures
 * all the essential functionalities required for any enterprise.
 * Copyright (C) 2006 OrangeHRM Inc., http://www.orangehrm.com
 *
 * OrangeHRM is free software: you can redistribute it and/or modify it under the terms of
 * the GNU General Public License as published by the Free Software Foundation, either
 * version 3 of the License, or (at your option) any later version.
 *
 * OrangeHRM is distributed in the hope that it will be useful, but WITHOUT ANY WARRANTY;
 * without even the implied warranty of MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.
 * See the GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License along with OrangeHRM.
 * If not, see <https://www.gnu.org/licenses/>.
 */

/**
 * Mantis 67256: project activity routes must honour the Project Admin's project boundary,
 * while every employee keeps reading any project's activities for timesheet entry.
 *
 * Test titles start with the test-plan id.
 *
 * Data (created through the admin API, then snapshotted):
 *   P1 (Customer A): Base, Logged (time logged)      admins: PA-B
 *   P2 (Customer B): Design, Build (time logged)     admins: PA-A, PA-B, Admin+PA
 *   P3 (Customer A): Base                            admins: -
 *   P4 (Customer A, deleted): Archive                admins: PA-A
 *   ESS-C reports to SUP-D.
 */

const API = '/api/v2';
const SNAPSHOT = 'projectActivityAuthorization';
const PASSWORD = 'Ohrm@Test1234';

const users = {
  admin: null, // from fixtures/user.json
  // Usernames need at least 5 characters.
  paA: {username: 'project.admin.a', password: PASSWORD},
  paB: {username: 'project.admin.b', password: PASSWORD},
  essC: {username: 'ess.user.c', password: PASSWORD},
  supD: {username: 'supervisor.d', password: PASSWORD},
  adminPa: {username: 'admin.pa', password: PASSWORD},
};

// Filled in by the seed; ids are stable across snapshot restores.
const ids = {emp: {}, project: {}, activity: {}, timesheet: {}};

const today = new Date().toISOString().slice(0, 10);

const loginAs = (user) => {
  cy.clearCookies();
  cy.apiLogin(user);
};

const call = (method, url, body) =>
  cy.request({method, url: `${API}${url}`, body, failOnStatusCode: false});

const activityNames = (projectId) =>
  call('GET', `/time/project/${projectId}/activities?limit=0`).then(({body}) =>
    body.data.map((activity) => activity.name),
  );

const activitiesSection = () =>
  cy.contains('.orangehrm-paper-container', 'Activities');

const activityRow = (name) => cy.contains('.oxd-table-card', name);

const dialog = () => cy.get('.orangehrm-dialog-modal');

const seed = () => {
  call('PUT', '/time/time-sheet-period', {startDay: 1});

  const employees = [
    ['paA', 'Ashley', 'Abel', 2],
    ['paB', 'Renukshan', 'Saputhanthri', 2],
    ['essC', 'Chaturanga', 'Namal', 2],
    ['supD', 'Indiran', 'Nadarajah', 2],
    ['adminPa', 'Linda', 'Anderson', 1],
  ];
  employees.forEach(([key, firstName, lastName, userRoleId]) => {
    cy.request('POST', `${API}/pim/employees`, {firstName, lastName}).then(
      ({body}) => {
        ids.emp[key] = body.data.empNumber;
        cy.request('POST', `${API}/admin/users`, {
          username: users[key].username,
          password: users[key].password,
          status: true,
          userRoleId,
          empNumber: body.data.empNumber,
        });
      },
    );
  });

  cy.then(() => {
    cy.request('POST', `${API}/pim/employees/${ids.emp.essC}/supervisors`, {
      empNumber: ids.emp.supD,
      reportingMethodId: 1,
    });
  });

  const customers = {};
  cy.request('POST', `${API}/time/customers`, {name: 'Customer A'}).then(
    ({body}) => (customers.a = body.data.id),
  );
  cy.request('POST', `${API}/time/customers`, {name: 'Customer B'}).then(
    ({body}) => (customers.b = body.data.id),
  );

  cy.then(() => {
    const projects = [
      ['p1', 'P1', customers.a, [ids.emp.paB]],
      ['p2', 'P2', customers.b, [ids.emp.paA, ids.emp.paB, ids.emp.adminPa]],
      ['p3', 'P3', customers.a, []],
      ['p4', 'P4', customers.a, [ids.emp.paA]],
    ];
    projects.forEach(([key, name, customerId, projectAdminsEmpNumbers]) => {
      cy.request('POST', `${API}/time/projects`, {
        customerId,
        name,
        description: `${name} description`,
        projectAdminsEmpNumbers,
      }).then(({body}) => (ids.project[key] = body.data.id));
    });
  });

  cy.then(() => {
    const activities = [
      ['p1Base', 'p1', 'Base'],
      ['p1Logged', 'p1', 'Logged'],
      ['p2Design', 'p2', 'Design'],
      ['p2Build', 'p2', 'Build'],
      ['p3Base', 'p3', 'Base'],
      ['p4Archive', 'p4', 'Archive'],
    ];
    activities.forEach(([key, project, name]) => {
      cy.request(
        'POST',
        `${API}/time/project/${ids.project[project]}/activities`,
        {
          name,
        },
      ).then(({body}) => (ids.activity[key] = body.data.id));
    });
  });

  // Log time on P1 › Logged and P2 › Build so those activities cannot be deleted.
  cy.then(() => {
    cy.request('POST', `${API}/time/employees/${ids.emp.essC}/timesheets`, {
      date: today,
    }).then(({body}) => {
      ids.timesheet.essC = body.data.id;
      cy.request(
        'PUT',
        `${API}/time/employees/timesheets/${body.data.id}/entries`,
        {
          entries: [
            {
              projectId: ids.project.p1,
              activityId: ids.activity.p1Logged,
              dates: {[today]: {duration: '01:00'}},
            },
            {
              projectId: ids.project.p2,
              activityId: ids.activity.p2Build,
              dates: {[today]: {duration: '01:00'}},
            },
          ],
          deletedEntries: [],
        },
      );
    });
    cy.request('POST', `${API}/time/employees/${ids.emp.paA}/timesheets`, {
      date: today,
    }).then(({body}) => (ids.timesheet.paA = body.data.id));
  });

  cy.then(() => {
    cy.request('DELETE', `${API}/time/projects`, {ids: [ids.project.p4]});
  });
};

describe('Time - project activity authorization (Mantis 67256)', function () {
  before(function () {
    cy.task('db:reset');
    cy.fixture('user').then(({admin}) => {
      users.admin = admin;
      loginAs(admin);
      seed();
    });
    cy.then(() => cy.task('db:snapshot', {name: SNAPSHOT}));
  });

  beforeEach(function () {
    cy.task('db:restore', {name: SNAPSHOT});
    cy.intercept('GET', '**/api/v2/time/project/*/activities*').as(
      'getActivities',
    );
    cy.intercept('GET', '**/api/v2/time/projects/*/activities/copy/*').as(
      'getCopyable',
    );
  });

  after(function () {
    cy.task('db:clearSnapshots', {names: [SNAPSHOT]});
  });

  // ------------------------------------------------------------------ A · fix verification

  describe('A · Project Admin against a foreign project', function () {
    beforeEach(function () {
      loginAs(users.paA);
    });

    it('A-01 cannot read the foreign project itself', function () {
      call('GET', `/time/projects/${ids.project.p1}`)
        .its('status')
        .should('eq', 403);
    });

    it('A-02 cannot add an activity to a foreign project', function () {
      call('POST', `/time/project/${ids.project.p1}/activities`, {
        name: 'Planted',
      })
        .its('status')
        .should('eq', 403);
      loginAs(users.admin);
      activityNames(ids.project.p1).should('not.include', 'Planted');
    });

    it('A-03 cannot rename an activity of a foreign project', function () {
      call(
        'PUT',
        `/time/project/${ids.project.p1}/activities/${ids.activity.p1Base}`,
        {
          name: 'Renamed',
        },
      )
        .its('status')
        .should('eq', 403);
      loginAs(users.admin);
      activityNames(ids.project.p1)
        .should('include', 'Base')
        .and('not.include', 'Renamed');
    });

    it('A-04 cannot delete an activity of a foreign project', function () {
      call('DELETE', `/time/project/${ids.project.p1}/activities`, {
        ids: [ids.activity.p1Base],
      })
        .its('status')
        .should('eq', 403);
      loginAs(users.admin);
      activityNames(ids.project.p1).should('include', 'Base');
    });

    it('A-05 cannot copy activities into a foreign project', function () {
      call(
        'POST',
        `/time/projects/${ids.project.p1}/activities/copy/${ids.project.p2}`,
        {
          activityIds: [ids.activity.p2Design],
        },
      )
        .its('status')
        .should('eq', 403);
      loginAs(users.admin);
      activityNames(ids.project.p1).should('not.include', 'Design');
    });

    it('A-06 cannot preview a copy into a foreign project', function () {
      call(
        'GET',
        `/time/projects/${ids.project.p1}/activities/copy/${ids.project.p2}`,
      )
        .its('status')
        .should('eq', 403);
    });

    it('A-07 an existing name on a foreign project answers 403, not 422', function () {
      call('POST', `/time/project/${ids.project.p1}/activities`, {name: 'Base'})
        .its('status')
        .should('eq', 403);
    });

    it('A-08 own project in the URL with a foreign activity id is not found', function () {
      call(
        'PUT',
        `/time/project/${ids.project.p2}/activities/${ids.activity.p1Base}`,
        {
          name: 'Renamed',
        },
      )
        .its('status')
        .should('eq', 404);
      call('DELETE', `/time/project/${ids.project.p2}/activities`, {
        ids: [ids.activity.p1Base],
      })
        .its('status')
        .should('eq', 404);
      loginAs(users.admin);
      activityNames(ids.project.p1).should('include', 'Base');
    });

    it('A-09 cannot add to a deleted project they administered', function () {
      call('POST', `/time/project/${ids.project.p4}/activities`, {
        name: 'Planted',
      })
        .its('status')
        .should('eq', 403);
    });

    it('A-10 cannot add to a project id that does not exist', function () {
      call('POST', '/time/project/999999/activities', {name: 'Planted'})
        .its('status')
        .should('eq', 403);
    });

    it('A-11 an ESS user cannot add an activity even to a project they log time on', function () {
      loginAs(users.essC);
      call('POST', `/time/project/${ids.project.p2}/activities`, {
        name: 'Planted',
      })
        .its('status')
        .should('eq', 403);
    });

    it('A-12 losing project-admin rights takes effect on the next request', function () {
      call('POST', `/time/project/${ids.project.p2}/activities`, {
        name: 'Before',
      })
        .its('status')
        .should('eq', 200);

      const setProjectAdmins = (projectId, change) =>
        call('GET', `/time/projects/${projectId}?model=detailed`).then(
          ({body}) => {
            call('PUT', `/time/projects/${projectId}`, {
              customerId: body.data.customer.id,
              name: body.data.name,
              description: body.data.description,
              projectAdminsEmpNumbers: change(
                body.data.projectAdmins.map((admin) => admin.empNumber),
              ),
            })
              .its('status')
              .should('eq', 200);
          },
        );

      loginAs(users.admin);
      // Keep PA-A a Project Admin elsewhere (deleted P4 does not count toward the role),
      // so the refusal below comes from the project check and not from the role permission.
      setProjectAdmins(ids.project.p3, (admins) => [...admins, ids.emp.paA]);
      setProjectAdmins(ids.project.p2, (admins) =>
        admins.filter((empNumber) => empNumber !== ids.emp.paA),
      );

      loginAs(users.paA);
      call('POST', `/time/project/${ids.project.p2}/activities`, {
        name: 'After',
      })
        .its('status')
        .should('eq', 403);
    });
  });

  // ------------------------------------------------------------------ B · Project Admin feature

  describe('B · Project Admin manages activities of own project', function () {
    beforeEach(function () {
      cy.clearCookies();
    });

    it('B-01 lists the activities of own project', function () {
      cy.loginTo(users.paA, `/time/saveProject/${ids.project.p2}`);
      cy.wait('@getActivities');
      activitiesSection().within(() => {
        activityRow('Design').should('exist');
        activityRow('Build').should('exist');
      });
    });

    it('B-02 adds an activity', function () {
      cy.loginTo(users.paA, `/time/saveProject/${ids.project.p2}`);
      cy.wait('@getActivities');
      activitiesSection().within(() => {
        cy.getOXD('button').contains('Add').click();
      });
      dialog().within(() => {
        cy.getOXDInput('Name').type('Review');
        cy.getOXD('button').contains('Save').click();
      });
      cy.toast('success', 'Successfully Saved');
      activitiesSection().within(() => activityRow('Review').should('exist'));
    });

    it('B-03 rejects a duplicate activity name', function () {
      cy.loginTo(users.paA, `/time/saveProject/${ids.project.p2}`);
      cy.wait('@getActivities');
      activitiesSection().within(() => {
        cy.getOXD('button').contains('Add').click();
      });
      dialog().within(() => {
        cy.getOXDInput('Name').type('Design');
        cy.getOXDInput('Name').isInvalid('Already exists');
      });
    });

    it('B-04 renames an activity', function () {
      cy.loginTo(users.paA, `/time/saveProject/${ids.project.p2}`);
      cy.wait('@getActivities');
      activitiesSection().within(() => {
        activityRow('Design').find('.bi-pencil-fill').click();
      });
      dialog().within(() => {
        cy.getOXDInput('Name').clear();
        cy.getOXDInput('Name').type('QA Review');
        cy.getOXD('button').contains('Save').click();
      });
      cy.toast('success', 'Successfully Updated');
      activitiesSection().within(() =>
        activityRow('QA Review').should('exist'),
      );
    });

    it('B-05 deletes an unused activity', function () {
      cy.loginTo(users.paA, `/time/saveProject/${ids.project.p2}`);
      cy.wait('@getActivities');
      activitiesSection().within(() => {
        activityRow('Design').find('.bi-trash').click();
      });
      cy.getOXD('button').contains('Yes, Delete').click();
      cy.toast('success', 'Successfully Deleted');
      activitiesSection().should('not.contain', 'Design');
    });

    it('B-06 cannot delete an activity with logged time', function () {
      cy.loginTo(users.paA, `/time/saveProject/${ids.project.p2}`);
      cy.wait('@getActivities');
      activitiesSection().within(() => {
        // A row with logged time keeps its checkbox inside a hidden wrapper, so it can't be selected.
        activityRow('Design')
          .find('.oxd-table-card-cell-hidden')
          .should('not.exist');
        activityRow('Build')
          .find('.oxd-table-card-cell-hidden')
          .should('exist');
        activityRow('Build').find('.bi-trash').click();
      });
      cy.toast(
        'error',
        'Not Allowed to Delete Project Activities Which Have Time Logged Against',
      );
      loginAs(users.paA);
      call('DELETE', `/time/project/${ids.project.p2}/activities`, {
        ids: [ids.activity.p2Build],
      })
        .its('status')
        .should('eq', 400);
    });

    it('B-07 copies activities from a foreign project into own project', function () {
      cy.loginTo(users.paA, `/time/saveProject/${ids.project.p2}`);
      cy.wait('@getActivities');
      activitiesSection().within(() => {
        cy.getOXD('button').contains('Copy From').click();
      });
      dialog().within(() => {
        cy.getOXDInput('Project Name').type('P1');
      });
      cy.get('.oxd-autocomplete-option').contains('P1').click();
      cy.wait('@getCopyable');
      dialog().within(() => {
        cy.contains('Base');
        cy.contains('Logged');
        cy.getOXD('button').contains('Save').click();
      });
      cy.toast('success', 'Successfully Updated');
      activitiesSection().within(() => activityRow('Base').should('exist'));
      loginAs(users.admin);
      activityNames(ids.project.p1).should('deep.equal', ['Base', 'Logged']);
    });

    it('B-08 reports when every activity already exists', function () {
      cy.loginTo(users.paB, `/time/saveProject/${ids.project.p1}`);
      cy.wait('@getActivities');
      activitiesSection().within(() => {
        cy.getOXD('button').contains('Copy From').click();
      });
      dialog().within(() => {
        cy.getOXDInput('Project Name').type('P3');
      });
      cy.get('.oxd-autocomplete-option').contains('P3').click();
      cy.wait('@getCopyable');
      dialog().within(() => {
        cy.getOXD('button').contains('Save').click();
        cy.contains('Already exists');
      });
    });

    it('B-09 a Project Admin of two projects manages both', function () {
      loginAs(users.paB);
      [ids.project.p1, ids.project.p2].forEach((projectId) => {
        call('POST', `/time/project/${projectId}/activities`, {
          name: 'Review',
        }).then(({status, body}) => {
          expect(status).to.eq(200);
          call('PUT', `/time/project/${projectId}/activities/${body.data.id}`, {
            name: 'Reviewed',
          })
            .its('status')
            .should('eq', 200);
          call('DELETE', `/time/project/${projectId}/activities`, {
            ids: [body.data.id],
          })
            .its('status')
            .should('eq', 200);
        });
      });
    });

    it('B-10 the edit page of a foreign project is refused', function () {
      cy.loginTo(users.paA, `/time/saveProject/${ids.project.p1}`);
      cy.contains('Credential Required');
      cy.get('@getActivities.all').should('have.length', 0);
    });
  });

  // ------------------------------------------------------------------ C · Admin

  describe('C · Admin', function () {
    it('C-01 manages activities on any project', function () {
      loginAs(users.admin);
      call(
        'PUT',
        `/time/project/${ids.project.p1}/activities/${ids.activity.p1Base}`,
        {
          name: 'Renamed',
        },
      )
        .its('status')
        .should('eq', 200);
      call('DELETE', `/time/project/${ids.project.p1}/activities`, {
        ids: [ids.activity.p1Base],
      })
        .its('status')
        .should('eq', 200);

      // The UI step comes last: switching sessions while Admin's editable project
      // form is open makes it fire a name check that fails and throws in the app.
      cy.clearCookies();
      cy.loginTo(users.admin, `/time/saveProject/${ids.project.p1}`);
      cy.wait('@getActivities');
      activitiesSection().within(() => {
        cy.getOXD('button').contains('Add').click();
      });
      dialog().within(() => {
        cy.getOXDInput('Name').type('Review');
        cy.getOXD('button').contains('Save').click();
      });
      cy.toast('success', 'Successfully Saved');
    });

    it('C-02 copies between any two projects', function () {
      loginAs(users.admin);
      call(
        'POST',
        `/time/projects/${ids.project.p1}/activities/copy/${ids.project.p2}`,
        {
          activityIds: [ids.activity.p2Design, ids.activity.p2Build],
        },
      )
        .its('status')
        .should('eq', 200);
      activityNames(ids.project.p1).should('include.members', [
        'Design',
        'Build',
      ]);
    });

    it('C-03 cannot add to a deleted project', function () {
      loginAs(users.admin);
      call('POST', `/time/project/${ids.project.p4}/activities`, {
        name: 'Planted',
      })
        .its('status')
        .should('eq', 403);
    });

    it('C-04 an Admin who is also a Project Admin can add to any project', function () {
      loginAs(users.adminPa);
      call('POST', `/time/project/${ids.project.p1}/activities`, {
        name: 'Review',
      })
        .its('status')
        .should('eq', 200);
    });
  });

  // ------------------------------------------------------------------ D · timesheets & reports

  describe('D · Activity dropdowns keep working for every role', function () {
    // Entry rows are the ones with a project field; the totals and "Add Row" rows have none.
    const lastEntryRow = () =>
      cy
        .get('.orangehrm-timesheet-table-body-row')
        .filter(':has(.oxd-autocomplete-text-input)')
        .last();

    const pickProjectInNewRow = (projectName) => {
      // "Add Row" is an icon button beside a text label, not a labelled button.
      cy.contains('.orangehrm-timesheet-table-body-row', 'Add Row')
        .find('button')
        .click();
      lastEntryRow()
        .find('.oxd-autocomplete-text-input input')
        .type(projectName);
      cy.get('.oxd-autocomplete-option').contains(projectName).click();
      cy.wait('@getActivities');
    };

    const openActivityDropdownInLastRow = () =>
      lastEntryRow().find('.oxd-select-text-input').click();

    beforeEach(function () {
      cy.clearCookies();
    });

    it('D-01 ESS picks activities of any project on their timesheet and saves', function () {
      cy.loginTo(users.essC, `/time/editTimesheet/${ids.timesheet.essC}`);
      pickProjectInNewRow('P3');
      openActivityDropdownInLastRow();
      cy.get('.oxd-select-option').contains('Base').click();
      lastEntryRow()
        .find('input.oxd-input')
        .not('.oxd-autocomplete-text-input input')
        .first()
        .type('2');
      cy.getOXD('button').contains('Save').click();
      cy.toast('success', 'Successfully Saved');
    });

    it('D-02 a Project Admin picks activities of a project they do not administer', function () {
      cy.loginTo(users.paA, `/time/editTimesheet/${ids.timesheet.paA}`);
      pickProjectInNewRow('P1');
      openActivityDropdownInLastRow();
      cy.get('.oxd-select-option')
        .should('contain', 'Base')
        .and('contain', 'Logged');
    });

    it('D-03 a Supervisor picks activities on a subordinate timesheet', function () {
      cy.loginTo(users.supD, `/time/editTimesheet/${ids.timesheet.essC}`);
      pickProjectInNewRow('P3');
      openActivityDropdownInLastRow();
      cy.get('.oxd-select-option').should('contain', 'Base');
    });

    it('D-04 ESS reads a single activity of any project', function () {
      loginAs(users.essC);
      call(
        'GET',
        `/time/project/${ids.project.p1}/activities/${ids.activity.p1Base}`,
      ).then(({status, body}) => {
        expect(status).to.eq(200);
        expect(body.data.name).to.eq('Base');
      });
    });

    it('D-05 a Project Admin drills into the activity details report', function () {
      cy.loginTo(
        users.paA,
        `/time/displayProjectActivityDetailsReport?projectId=${ids.project.p2}&activityId=${ids.activity.p2Build}`,
      );
      cy.wait('@getActivities');
      cy.getOXDInput('Activity Name').click();
      cy.get('.oxd-select-option')
        .should('contain', 'Build')
        .and('contain', 'Design');
    });

    it('D-06 Admin filters the employee time report by activity', function () {
      cy.loginTo(users.admin, '/time/displayEmployeeReportCriteria');
      cy.getOXDInput('Project Name').type('P1');
      cy.get('.oxd-autocomplete-option').contains('P1').click();
      cy.wait('@getActivities');
      cy.getOXDInput('Activity Name').click();
      cy.get('.oxd-select-option')
        .should('contain', 'Base')
        .and('contain', 'Logged');
    });

    it('D-07 duplicate timesheet rows and activity names are still detected', function () {
      loginAs(users.essC);
      call(
        'GET',
        `/time/validation/${ids.timesheet.essC}/project-activity?projectId=${ids.project.p1}&activityId=${ids.activity.p1Logged}`,
      )
        .its('body.data.duplicate')
        .should('eq', true);
      call(
        'GET',
        `/time/validation/${ids.timesheet.essC}/project-activity?projectId=${ids.project.p1}&activityId=${ids.activity.p1Base}`,
      )
        .its('body.data.duplicate')
        .should('eq', false);

      loginAs(users.admin);
      call(
        'GET',
        `/time/validation/activity-name/${ids.project.p1}?activityName=Base`,
      )
        .its('body.data.valid')
        .should('eq', false);
    });
  });
});
