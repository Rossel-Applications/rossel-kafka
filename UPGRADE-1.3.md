# Upgrade from 1.2 to 1.3

## Backward compatibility breaks

### Symfony 6.4 is no longer supported

rossel-kafka now requires Symfony 7.4 or 8 (`^7.4 || ^8.0`). Symfony 6.4 and 7.0 to 7.3 are no longer installable. Upgrade your app to Symfony 7.4, the long-term support version, before updating the bundle.

### The commands are invokable

`ListenCommand` and `InitializeTopicsCommand` no longer extend `Symfony\Component\Console\Command\Command`: they are invokable commands, with `__invoke()` and `#[AsCommand]`. Apps load them as before, from their attribute (FrameworkBundle on Symfony 7.4, ConsoleBundle on 8).

Code that uses them as `Command` objects wraps them first, for instance in a test that reads their name:

```diff
-$listenCommand->getName();
+(new Command(code: $listenCommand))->getName();
```

`CommandTester` and `Application::addCommand()` take them as they are.

### `--topics` requires a value

`rossel:kafka:listen --topics`, without a value, used to listen to every topic. It is now refused. To listen to every topic, leave the option out.

## Behaviour changes

### The listener exits with 0 when it is stopped

On SIGTERM or SIGINT (a redeploy, a scale down, Ctrl+C), `rossel:kafka:listen` now stops its child processes and exits with 0. On Symfony 8.2 it exited with 143 (128 + SIGTERM), so the platform reported each redeploy as a failed exit. Its children used to be killed (SIGKILL) when the parent exited; they now get SIGTERM. The message being processed is still not committed, and is read again on restart. This needs the `pcntl` extension. No action required.
