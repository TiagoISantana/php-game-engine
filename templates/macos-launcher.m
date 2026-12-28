#import <AppKit/AppKit.h>

static int showLaunchError(NSString *details)
{
    [NSApplication sharedApplication];
    [NSApp setActivationPolicy:NSApplicationActivationPolicyAccessory];
    if (@available(macOS 14.0, *)) {
        [NSApp activate];
    } else {
        [NSApp activateIgnoringOtherApps:YES];
    }

    NSAlert *alert = [[NSAlert alloc] init];
    alert.alertStyle = NSAlertStyleCritical;
    alert.messageText = @"Could not start the game";
    alert.informativeText = details;
    [alert runModal];
    return EXIT_FAILURE;
}

int main(void)
{
    @autoreleasepool {
        NSURL *script = [NSBundle.mainBundle URLForResource:@"launch" withExtension:@"sh" subdirectory:@"bin"];
        if (script == nil) {
            return showLaunchError(@"The game's bin/launch.sh file is missing.");
        }

        NSPipe *output = [NSPipe pipe];
        NSTask *game = [[NSTask alloc] init];
        game.executableURL = [NSURL fileURLWithPath:@"/bin/sh"];
        game.arguments = @[script.path];
        game.standardInput = [NSFileHandle fileHandleWithNullDevice];
        game.standardOutput = output;
        game.standardError = output;

        NSError *error = nil;
        if (![game launchAndReturnError:&error]) {
            return showLaunchError(error.localizedDescription);
        }

        // Drain logs while the game runs and keep the most recent output for a Finder launch error.
        const NSUInteger outputLimit = 4096;
        NSMutableData *recentOutput = [NSMutableData data];
        NSFileHandle *reader = output.fileHandleForReading;
        while (true) {
            @autoreleasepool {
                NSData *chunk = [reader readDataOfLength:outputLimit];
                if (chunk.length == 0) {
                    break;
                }
                [recentOutput appendData:chunk];
                if (recentOutput.length > outputLimit) {
                    NSRange excess = NSMakeRange(0, recentOutput.length - outputLimit);
                    [recentOutput replaceBytesInRange:excess withBytes:NULL length:0];
                }
            }
        }
        [game waitUntilExit];
        if (game.terminationStatus == 0) {
            return EXIT_SUCCESS;
        }

        NSString *details = [[NSString alloc] initWithData:recentOutput encoding:NSUTF8StringEncoding];
        if (details.length == 0) {
            details = [NSString stringWithFormat:@"The game exited with status %d.", game.terminationStatus];
        }
        return showLaunchError(details);
    }
}
