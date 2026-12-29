// swift-tools-version:5.9
import PackageDescription

let package = Package(
    name: "SocialFlowIsland",
    platforms: [.macOS(.v13)],
    targets: [
        .executableTarget(name: "SocialFlowIsland", path: "Sources/SocialFlowIsland")
    ]
)
