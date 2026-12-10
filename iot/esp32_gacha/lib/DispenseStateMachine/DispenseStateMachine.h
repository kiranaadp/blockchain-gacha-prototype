#pragma once

#include <algorithm>
#include <cstddef>
#include <string>
#include <vector>

namespace gacha {

enum class DispenseState {
    IDLE = 0,
    ACTUATING = 1,
    DISPENSED = 2,
    FAILED = 3,
    UNKNOWN = 4
};

enum class CommandDecision {
    START_ACTUATION,
    IGNORE_DUPLICATE_OR_LOCKED
};

class IStateStorage {
public:
    virtual ~IStateStorage() = default;
    virtual DispenseState loadState() = 0;
    virtual std::string loadLastDispenseId() = 0;
    virtual void saveState(DispenseState state, const std::string& dispenseId) = 0;
    virtual std::vector<std::string> loadProcessedHistory() = 0;
    virtual void saveProcessedHistory(const std::vector<std::string>& history) = 0;
};

inline const char* stateToString(DispenseState state) {
    switch (state) {
        case DispenseState::IDLE:
            return "IDLE";
        case DispenseState::ACTUATING:
            return "ACTUATING";
        case DispenseState::DISPENSED:
            return "DISPENSED";
        case DispenseState::FAILED:
            return "FAILED";
        case DispenseState::UNKNOWN:
            return "UNKNOWN";
    }
    return "UNKNOWN";
}

/**
 * Hardware-independent state machine enforcing Section 5.4 invariants:
 * 1. Persist state and dispense_id before actuator movement.
 * 2. If power/network fails mid-ACTUATING, boot recovery enters UNKNOWN and never re-actuates.
 * 3. Persistent bounded NVS history (up to kHistoryCapacity) blocks duplicate/replayed
 *    MQTT QoS 1 dispense_ids across reboots and subsequent pull cycles.
 */
class DispenseStateMachine {
public:
    static constexpr std::size_t kHistoryCapacity = 32;

    explicit DispenseStateMachine(IStateStorage& storage) : storage_(storage) {}

    DispenseState recoverOnBoot() {
        state_ = storage_.loadState();
        lastDispenseId_ = storage_.loadLastDispenseId();
        processedHistory_ = storage_.loadProcessedHistory();

        if (state_ == DispenseState::ACTUATING) {
            state_ = DispenseState::UNKNOWN;
            storage_.saveState(state_, lastDispenseId_);
        }
        return state_;
    }

    CommandDecision onDispenseCommand(const std::string& dispenseId) {
        if (dispenseId.empty()) {
            return CommandDecision::IGNORE_DUPLICATE_OR_LOCKED;
        }
        if (state_ != DispenseState::IDLE) {
            return CommandDecision::IGNORE_DUPLICATE_OR_LOCKED;
        }
        if (dispenseId == lastDispenseId_ || hasProcessedId(dispenseId)) {
            return CommandDecision::IGNORE_DUPLICATE_OR_LOCKED;
        }

        // Persist ACTUATING + dispenseId in NVS BEFORE moving the actuator.
        state_ = DispenseState::ACTUATING;
        lastDispenseId_ = dispenseId;
        storage_.saveState(state_, lastDispenseId_);
        return CommandDecision::START_ACTUATION;
    }

    DispenseState completeActuation(bool itemDetected) {
        if (state_ != DispenseState::ACTUATING) {
            return state_;
        }
        state_ = itemDetected ? DispenseState::DISPENSED : DispenseState::FAILED;
        recordProcessedId(lastDispenseId_);
        storage_.saveProcessedHistory(processedHistory_);
        storage_.saveState(state_, lastDispenseId_);
        return state_;
    }

    bool resetForNextCycleIfTerminal() {
        if (state_ == DispenseState::DISPENSED || state_ == DispenseState::FAILED) {
            state_ = DispenseState::IDLE;
            storage_.saveState(state_, lastDispenseId_);
            return true;
        }
        return false;
    }

    bool reconcile(const std::string& dispenseId) {
        if (state_ != DispenseState::UNKNOWN && state_ != DispenseState::DISPENSED &&
            state_ != DispenseState::FAILED) {
            return false;
        }
        if (!dispenseId.empty() && dispenseId != lastDispenseId_) {
            return false;
        }
        if (!lastDispenseId_.empty()) {
            recordProcessedId(lastDispenseId_);
            storage_.saveProcessedHistory(processedHistory_);
        }
        state_ = DispenseState::IDLE;
        storage_.saveState(state_, lastDispenseId_);
        return true;
    }

    bool hasProcessedId(const std::string& dispenseId) const {
        return std::find(processedHistory_.begin(), processedHistory_.end(), dispenseId) !=
            processedHistory_.end();
    }

    DispenseState state() const { return state_; }
    const std::string& lastDispenseId() const { return lastDispenseId_; }
    const std::vector<std::string>& processedHistory() const { return processedHistory_; }

private:
    void recordProcessedId(const std::string& dispenseId) {
        if (dispenseId.empty() || hasProcessedId(dispenseId)) {
            return;
        }
        processedHistory_.push_back(dispenseId);
        while (processedHistory_.size() > kHistoryCapacity) {
            processedHistory_.erase(processedHistory_.begin());
        }
    }

    IStateStorage& storage_;
    DispenseState state_ = DispenseState::IDLE;
    std::string lastDispenseId_;
    std::vector<std::string> processedHistory_;
};

}  // namespace gacha
