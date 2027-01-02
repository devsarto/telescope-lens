# Alerts and tasks

Open **Settings > Connections > Add a connection**. Each form says where to find what it asks for. Then press **Send a test**.

![Choosing a service](images/connections.webp)

## Who is told, and when

| You choose | |
|---|---|
| **Issues** | New ones, those that came back, or both |
| **Environments** | Such as `production`. An issue that began on staging is told when it reaches production |
| **Quiet hours** | Alerts wait, and come as one message afterwards |
| **Daily summary** | How many issues are new, came back and are open |

Every connection also hears when a scheduled task fails or does not start, and when [backups](backup.md) stop working. Slow
requests and N+1 queries never send an alert.

To get links in alerts, set the address of your dashboard, and run `php artisan lens:install`:

```ini
LENS_WEB_URL=https://lens.example.com
```

## Create tasks in Jira or ClickUp

Add the connection in the same place. Each issue then has a button that creates one task, and afterwards a link to it. Lens
creates nothing by itself and copies no status back.

| | You need |
|---|---|
| **Jira Cloud** | Your address, an e-mail with [an API token](https://id.atlassian.com/manage-profile/security/api-tokens) (without scopes), the project key and the type of task |
| **ClickUp** | An API token, and the number of the list: the last one in its "Copy link" address |

Use an account that can only see and create tasks in that project: Lens can do what its token can.

## A mail server or webhook in your own network

The dashboard refuses private addresses, so that nobody can explore your network with it. Use the command instead:

```bash
sudo -u www-data storage/lens/lensd connection add -db storage/lens/lens.sqlite mail team
```

`connection list`, `try` and `remove` work the same way.

<sub>Not tested yet with real accounts: Slack, mail, Jira and ClickUp. A webhook was.</sub>
