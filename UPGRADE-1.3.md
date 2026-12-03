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
