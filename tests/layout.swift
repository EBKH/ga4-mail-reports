import Cocoa
import WebKit

// Local rendering test. No network requests or external browser session.
final class Probe: NSObject, WKNavigationDelegate {
    let widths = [320, 390, 640]
    var index = 0
    var web: WKWebView!
    func next() {
        if index == widths.count { exit(0) }
        web = WKWebView(frame: NSRect(x: 0, y: 0, width: widths[index], height: 844))
        web.navigationDelegate = self
        web.loadHTMLString(try! String(contentsOfFile: CommandLine.arguments[1], encoding: .utf8), baseURL: nil)
    }
    func webView(_ view: WKWebView, didFinish navigation: WKNavigation!) {
        view.evaluateJavaScript("[document.documentElement.scrollWidth,document.querySelectorAll('h2').length]") { result, error in
            guard let values = result as? [Int], values == [self.widths[self.index], 8] else { print("Fallo", result as Any); exit(1) }
            print("WebKit", values)
            if self.index == 1 && CommandLine.arguments.count > 2 {
                view.takeSnapshot(with: nil) { image, _ in
                    guard let image = image, let rep = NSBitmapImageRep(data: image.tiffRepresentation!) else { exit(1) }
                    try! rep.representation(using: .png, properties: [:])!.write(to: URL(fileURLWithPath: CommandLine.arguments[2]))
                    self.index += 1
                    self.next()
                }
            } else {
                self.index += 1
                self.next()
            }
        }
    }
}
let app = NSApplication.shared
let probe = Probe()
probe.next()
DispatchQueue.main.asyncAfter(deadline: .now()+30) { exit(2) }
app.run()
